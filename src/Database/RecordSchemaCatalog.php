<?php

declare(strict_types=1);

namespace Ichiloto\Editor\Database;

use Ichiloto\Engine\Messaging\Dialogue\ChoiceKind;
use Ichiloto\Engine\Field\MapDoorReference;
use Ichiloto\Editor\Dialogue\DialogueLineSpeaker;
use Ichiloto\Engine\Animations\EffectScale;
use Ichiloto\Engine\Animations\Timelines\EffectPresentation;
use Ichiloto\Engine\Animations\Timelines\EffectTimelineLibrary;
use Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline;
use Ichiloto\Engine\Battle\Presentation\BattlerContact;
use Ichiloto\Engine\Entities\Enemies\EnemyHabitat;
use Ichiloto\Editor\Dialogue\DialoguePortraitFields;
use Ichiloto\Editor\Dialogue\DialogueSpeakerFields;
use Ichiloto\Editor\Field\PlayerPresentationFields;

use Closure;
use LogicException;

use Ichiloto\Editor\ActorStatPreview;
use Ichiloto\Editor\Database\Projections\BattlerBindingProjection;
use Ichiloto\Editor\Database\Projections\KeyedListProjection;
use Ichiloto\Editor\Actors\ActorAuthoring;
use Ichiloto\Editor\Database\Projections\KnowledgeEnemyMappingProjection;
use Ichiloto\Editor\Database\Projections\KnowledgeRecordTypeProjection;
use Ichiloto\Editor\Database\Projections\KnowledgeReportProjection;
use Ichiloto\Editor\Database\Projections\OptimizationExclusionProjection;
use Ichiloto\Editor\Database\Projections\OptimizationOutcomeProjection;
use Ichiloto\Editor\Database\Projections\OptimizationWeightProjection;
use Ichiloto\Editor\EquipmentOptimizationPolicy;
use Ichiloto\Editor\ProjectConfig;
use Ichiloto\Editor\Field\ProjectNpc;
use Ichiloto\Editor\Inspector\InputControl;
use Ichiloto\Editor\Inspector\InputControlType;
use Ichiloto\Editor\PermanentGrowthCatalog;
use Ichiloto\Engine\Entities\States\State;
use Ichiloto\Engine\Entities\States\StateDisposition;
use Ichiloto\Engine\Scenes\Arena\ProjectBattleTest;
use Ichiloto\Engine\Progression\LevelUpRecovery;
use Ichiloto\Engine\Progression\ProgressionSettings;
use Ichiloto\Engine\Field\DashSettings;
use Ichiloto\Engine\Animations\Animation;
use Ichiloto\Engine\Animations\ActionMovement;
use Ichiloto\Engine\Animations\AnimationTargetPosition;
use Ichiloto\Engine\Animations\SourceEffectAnchor;
use Ichiloto\Editor\Events\ScriptReferenceScope;
use Ichiloto\Editor\Field\NpcBedFields;
use Ichiloto\Editor\Field\NpcPlacementFields;
use Ichiloto\Editor\Events\ScriptReferenceSource;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandDefinition;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandCatalog;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandField;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandFieldKind;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandReference;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandRegistry;
use Ichiloto\Engine\Battle\Events\BattleEventSpan;
use Ichiloto\Engine\Events\Interpreter\EventExecutionScope;
use Ichiloto\Engine\Events\Interpreter\EventInterpreter;
use Ichiloto\Engine\Events\Triggers\DialogueEventTrigger;
use Ichiloto\Engine\Events\Triggers\ScriptEventTrigger;
use Ichiloto\Engine\Entities\Enemies\Enemy;
use Ichiloto\Engine\Entities\Enemies\EnemyCatalog;
use Ichiloto\Engine\Entities\Enumerations\ItemScopeNumber;
use Ichiloto\Engine\Entities\Enumerations\ItemScopeSide;
use Ichiloto\Engine\Entities\Enumerations\ItemScopeStatus;
use Ichiloto\Engine\Entities\Enumerations\Occasion;
use Ichiloto\Engine\Entities\Skills\Skill;
use Ichiloto\Engine\Entities\Skills\SkillCatalog;
use Ichiloto\Engine\Entities\Skills\SkillDraft;
use Ichiloto\Engine\Entities\Skills\SkillRecord;
use Ichiloto\Engine\Entities\Skills\SkillResolutionScope;
use Ichiloto\Engine\Entities\Skills\SkillSecondaryTrigger;
use Ichiloto\Engine\Field\MapAtlasTerrain;
use Ichiloto\Engine\Rendering\Tilesets\TerrainKind;
use Ichiloto\Engine\Rendering\Tilesets\TerrainPassage;
use Ichiloto\Engine\Rendering\Tilesets\TileAppearance;
use Ichiloto\Engine\Rendering\Tilesets\TileLayerOffset;
use Ichiloto\Engine\Rendering\Tilesets\Tileset;
use Ichiloto\Engine\Rendering\Tilesets\TilesetAppearance;
use Ichiloto\Engine\Rendering\Tilesets\TilesetPiece;
use Ichiloto\Engine\Rendering\Tilesets\TilesetSheet;
use Ichiloto\Engine\Rendering\Tilesets\TilesetThicket;
use Ichiloto\Engine\Quests\QuestObjectiveType;
use Ichiloto\Engine\Income\IncomeCadence;
use Ichiloto\Engine\Income\IncomeCatalog;
use Ichiloto\Engine\Income\IncomeDelivery;
use Ichiloto\Engine\Income\IncomeSchedule;
use Ichiloto\Engine\Quests\QuestWaymarkSubject;
use Ichiloto\Engine\Battle\Enumerations\BattleEngineType;
use Ichiloto\Engine\Battle\Presentation\BattlePoseRole;
use Ichiloto\Engine\Battle\Presentation\BattlePresentationCatalog;
use Ichiloto\Engine\Battle\Presentation\BattlerBindings;
use Ichiloto\Engine\Core\Enumerations\MovementHeading;
use Ichiloto\Editor\Database\Projections\WholeFileProjection;
use Ichiloto\Engine\Entities\Enumerations\ActionConditionType;
use Ichiloto\Engine\Entities\Enumerations\ItemUserType;
use Ichiloto\Engine\Progress\Knowledge\KnowledgeProgressService;
use Ichiloto\Engine\Entities\Inventory\InventoryItem;
use Ichiloto\Engine\Entities\Inventory\ItemCatalog;
use Ichiloto\Engine\Entities\Inventory\ItemRecord;
use Ichiloto\Engine\Entities\Enumerations\ValueBasis;
use Ichiloto\Engine\Entities\Inventory\EquipmentSlotType;
use Ichiloto\Engine\Entities\Enumerations\ArmorType;
use Ichiloto\Engine\Entities\Enumerations\WeaponType;
use Ichiloto\Engine\Entities\Character;

/**
 * The schemas behind the Database categories added in Phase 6.
 *
 * Whether a category can be *written* is not declared here — it is detected
 * when the file loads (see `PhpDataFile`). What these schemas declare is
 * where records live, what an entry is called, and which fields the settings
 * pane shows. Categories whose authored files are PHP constructor calls
 * (`items.php`) still get real field lists, because browsing an item is
 * useful even when the editor refuses to rewrite it.
 */
final class RecordSchemaCatalog
{
    /** A skill's battle message where none is authored: the Engine shows the action's name. */
    public const string SKILL_MESSAGE_DEFAULT = '%2';

    /** How a skit without a backdrop of its own reads: it shows the backdrop of the place it plays in. */
    public const string SKIT_BACKDROP_NONE = 'None: the place\'s backdrop';

    /**
     * The event-script command types built into the engine's interpreter.
     *
     * Imported from the runtime so the editor cannot drift into a duplicate
     * command vocabulary. Registered commands join them through
     * getEventCommandTypes().
     */
    public const array EVENT_COMMAND_TYPES = EventInterpreter::COMMAND_TYPES;

    /**
     * The stats a class grows by a curve, in `ClassStore`'s order, with the
     * abbreviations their rows are labelled by.
     */
    private const array CLASS_CURVE_STATS = [
        'totalHp' => 'HP', 'totalMp' => 'MP', 'attack' => 'ATK', 'defence' => 'DEF', 'magicAttack' => 'MAT',
        'magicDefence' => 'MDF', 'speed' => 'SPD', 'grace' => 'GRC', 'evasion' => 'EVA',
    ];

    /**
     * Returns every schema-driven category, keyed by Database category key.
     *
     * @return array<string, RecordSchema>
     */
    public static function all(bool $graphical = false, ?ScriptCommandCatalog $commands = null): array
    {
        $schemas = [
            self::classes(),
            self::quests(),
            self::incomeSchedules(),
            self::system(),
            self::states(),
            self::troops($commands),
            self::animations(),
            self::battleEntryRules(),
            SuperMoveFields::getSchema(),
            \Ichiloto\Editor\Progression\WorldAbilityFields::getSchema(),
            \Ichiloto\Editor\Progression\TutorialFields::getSchema($commands),
            \Ichiloto\Editor\Progression\AchievementFields::getSchema(),
            self::items(),
            self::weapons(),
            self::armors(),
            self::enemies(),
            self::skills(),
            MasteryFields::getRegionSchema(),
            MasteryFields::getBranchSchema(),
            MasteryFields::getHeldSkillSchema(),
            MasteryFields::getMapSchema($graphical),
            self::skits(),
            self::knowledgeSubjects(),
            self::knowledgeReports(),
            self::knowledgeRecordTypes(),
            self::knowledgeEnemyMappings(),
            self::permanentGrowth(),
            self::optimizeWeights(),
            self::optimizeOutcomes(),
            self::optimizeExclusions(),
            self::commonEvents($graphical, $commands),
            self::terms(),
            WordFormFields::getSchema(),
            \Ichiloto\Editor\Field\MapCategoryFields::getSchema(),
            \Ichiloto\Editor\Field\MapRoleFields::getSchema(),
            \Ichiloto\Editor\Field\PlaceTypeFields::getSchema(),
            \Ichiloto\Editor\Field\RegionFields::getSchema(),
            DialoguePortraitFields::getSchema(),
            DialogueSpeakerFields::getSchema(),
            FieldCueFields::getSchema(),
            self::configuration($graphical),
            self::types(),
            self::tilesets($graphical),
            self::battlerArt('actors'),
            self::battlerArt('enemies'),
            self::battleScaleReference(),
            ...($graphical ? [PlayerPresentationFields::getSchema(), \Ichiloto\Editor\Field\FieldResourceFields::getSchema(),
                \Ichiloto\Editor\Field\TextRoleFields::getSchema(), MenuThemeFields::getSchema(),
                BattleArenaFields::getSchema(), BattleArenaFields::getDefaultSchema()] : []),
        ];

        $keyed = [];

        foreach ($schemas as $schema) {
            $keyed[$schema->key] = $schema;
        }

        return $keyed;
    }

    /**
     * Returns the schema for a category key, when one exists.
     *
     * @param string $key The Database category key.
     * @return RecordSchema|null
     */
    public static function forKey(string $key, ?ScriptCommandCatalog $commands = null): ?RecordSchema
    {
        return self::all(commands: $commands)[$key] ?? null;
    }

    /**
     * Status effects — `assets/Data/states.php`, a plain array the engine's
     * `StateRegistry` reads. Fully editable.
     *
     * @return RecordSchema
     */
    private static function states(): RecordSchema
    {
        return new RecordSchema(
            key: 'states',
            entryNoun: 'state',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/Data/states.php',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('name', 'Name'),
                new RecordField('icon', 'Icon'),
                new RecordField('description', 'Description'),
                new RecordField('durationTurns', 'Duration Turns', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('tickFormula', 'Tick Formula', removeWhenEmpty: true),
                RecordField::boolean('preventsAction', 'Prevents Action'),
                RecordField::boolean('persistsAfterBattle', 'Persists After Battle'),
                // The badge text menus and battle show where no icon art is bound.
                new RecordField('label', 'Badge Label', removeWhenEmpty: true, displayDefault: '(from the name)'),
                // Outside battle: steps walked per turn of the tick formula, and whether that can knock out.
                new RecordField('fieldTickSteps', 'Field Steps Per Turn', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '(not in the field)'),
                RecordField::boolean('fieldTickKnocksOut', 'Field Ticks Knock Out'),
                // Inns and full party recovery cure it unless the author says otherwise.
                RecordField::boolean('curedByRest', 'Cured By Rest', removeWhenEmpty: false, displayDefault: 'true'),
                // Whether it harms, enhances or is neutral to its bearer; battle poses follow it.
                new RecordField('disposition', 'Disposition',
                    options: array_map(static fn(StateDisposition $disposition): string => $disposition->value, StateDisposition::cases()),
                    removeWhenEmpty: true, displayDefault: StateDisposition::HARMFUL->value),
                // A bearer of this state counters while it is active.
                self::counterAttackField(),
                // Protection: scales every hit a guard could block (0.5 halves it, 0 blocks it).
                new RecordField('damageTakenRate', 'Damage Taken Rate', InputControlType::FLOAT, removeWhenEmpty: true, displayDefault: '1 (unchanged)'),
                new RecordField('atbRate', 'ATB Fill Rate', InputControlType::FLOAT, removeWhenEmpty: true, displayDefault: '1 (unchanged)'),
                new RecordField('accuracyModifier', 'Accuracy Modifier (Points)', InputControlType::INTEGER,
                    removeWhenEmpty: true, displayDefault: '0 (unchanged)'),
                // Scales the physical damage the bearer deals while active (0.8 deals 80%).
                new RecordField('physicalDamageDealtRate', 'Physical Damage Dealt Rate', InputControlType::FLOAT,
                    removeWhenEmpty: true, displayDefault: '1 (unchanged)'),
                // Cover: the bearer takes the single-target hits meant for its weakest ally.
                RecordField::boolean('coversAllies', 'Covers Allies'),
                // Confusion: the chance each turn that the bearer attacks a random battler of either side instead.
                new RecordField('confusionChancePercent', 'Confusion Chance %', InputControlType::INTEGER, removeWhenEmpty: true,
                    displayDefault: '0 (never)'),
            ],
            labelKey: 'name',
            identityKey: 'id',
            blank: [
                'id' => 'new-state',
                'name' => 'New State',
                'icon' => '',
                'description' => '',
            ],
            saveCheck: self::checkStates(...),
        );
    }

    /**
     * Why the Engine could not read the states file as it would be saved: each
     * entry goes through the Engine's own state reader, which would otherwise
     * skip an invalid state at runtime.
     *
     * @param array<array-key, mixed> $whole The states, as they would be saved.
     * @param string $projectRoot The project root.
     * @return string|null Why, or null when every state reads.
     */
    public static function checkStates(array $whole, string $projectRoot): ?string
    {
        foreach ($whole as $index => $entry) {
            try {
                State::fromArray(is_array($entry) ? $entry : []);
            } catch (\InvalidArgumentException $error) {
                return sprintf('State %d could not be read as it would be saved: %s', intval($index) + 1, $error->getMessage());
            }
        }

        return null;
    }

    /**
     * Encounter groups — `assets/Data/troops.php`, a plain array read through
     * the engine's `get_troop()` helper. Fully editable, members included.
     *
     * @return RecordSchema
     */
    /**
     * Animations -- `assets/Data/animations.php`, the list the Engine's
     * AnimationLibrary reads. A record names the effect timelines it plays on
     * the caster and the target, and the battle roles it plays for; a role
     * plays one animation, so taking one another record holds is refused.
     * An older record's own frames and cues are kept exactly as written and
     * shown read-only beside the position they play at: the Engine still
     * plays them through its importer, and new animation is authored as
     * effect timelines.
     */
    private static function animations(): RecordSchema
    {
        $flashStepMovements = array_column(array_filter(
            ActionMovement::cases(), static fn(ActionMovement $movement): bool => $movement->isFlashStep()), 'value');
        $fields = [
            new RecordField('id', 'Id', InputControlType::INTEGER, isReadOnly: true),
            new RecordField('name', 'Name'),
            new RecordField('movement', 'Movement', options: array_column(ActionMovement::cases(), 'value'),
                removeWhenEmpty: true, displayDefault: ActionMovement::STEP->value),
            RecordField::reference('sourceEffect', 'Caster Effect', 'effects', allowsNone: true, noneLabel: '(none)'),
            RecordField::reference('targetEffect', 'Target Effect', 'effects', allowsNone: true, noneLabel: '(none)'),
            new RecordField('targetImpactSeconds', 'Target Impact Delay (Seconds)', InputControlType::FLOAT,
                removeWhenEmpty: true, displayDefault: '(effect timing)'),
            new RecordField('roles', 'Roles', codec: RecordFieldCodec::CSV_LIST, removeWhenEmpty: true,
                reference: 'animation_roles', uniqueAcrossRecords: true),
        ];
        // When a graphical battle starts the caster effect: in its own phase (the Engine's default, omitted), or
        // at the target phase's start, on the caster, beside the target effect and the pose's impact entry.
        $anchor = new RecordField('sourceEffectAnchor', 'Caster Effect Starts', options: ['', SourceEffectAnchor::TARGET->value],
            removeWhenEmpty: true, displayDefault: SourceEffectAnchor::SOURCE->value);
        $flashStep = [
            new RecordField('flashStep.fps', 'Flash Step FPS', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('flashStep.guardFrames', 'Guard Frames', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('flashStep.advanceFrames', 'Outbound Frames', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('flashStep.holdFrames', 'Planted Hold Frames', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('flashStep.returnFrames', 'Return Frames', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('flashStep.settleFrames', 'Settle Frames', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('flashStep.echoes', 'Transit Echoes', InputControlType::INTEGER),
            new RecordField('flashStep.overlapEffectTail', 'Effects Continue During Return',
                InputControlType::BOOLEAN, removeWhenEmpty: true),
            new RecordField('flashStep.placeTransitOnPoseKeys', 'Hold Position for Each Transit Pose',
                InputControlType::BOOLEAN, removeWhenEmpty: true),
            new RecordField('flashStep.useTargetTimelineClock', 'Fit Flash Step Inside Target Timeline',
                InputControlType::BOOLEAN, removeWhenEmpty: true),
            RecordField::reference('flashStep.wake.image', 'Transit Wake Image', 'png_assets', allowsNone: true),
            new RecordField('flashStep.wake.crop', 'Transit Wake Source Crop', codec: RecordFieldCodec::SOURCE_RECT, removeWhenEmpty: true),
            new RecordField('flashStep.wake.baseWidth', 'Wake Base Width (Body Units)', InputControlType::FLOAT, removeWhenEmpty: true),
            new RecordField('flashStep.wake.maxWidth', 'Wake Max Width (Body Units)', InputControlType::FLOAT, removeWhenEmpty: true),
            new RecordField('flashStep.wake.height', 'Wake Height (Body Units)', InputControlType::FLOAT, removeWhenEmpty: true),
            new RecordField('flashStep.wake.offsetY', 'Wake Top (Body Units Below Ground)', InputControlType::FLOAT),
            new RecordField('flashStep.wake.outboundGap', 'Outbound Wake Gap (Body Units)', InputControlType::FLOAT),
            new RecordField('flashStep.wake.widthPerDistance', 'Wake Width per Horizontal Distance', InputControlType::FLOAT),
            new RecordField('flashStep.wake.opacityPercent', 'Wake Opacity Samples (%)', codec: RecordFieldCodec::CSV_INTEGERS, removeWhenEmpty: true),
        ];
        $legacy = [
            new RecordField('position', 'Legacy Position',
                options: array_map(static fn(AnimationTargetPosition $position): string => $position->value, AnimationTargetPosition::cases()),
                removeWhenEmpty: true),
            new RecordField('maxFrames', 'Legacy Frame Count', InputControlType::INTEGER, isReadOnly: true),
            new RecordField('frames', 'Legacy Frames', isReadOnly: true),
            new RecordField('cues', 'Legacy Cues', isReadOnly: true),
        ];

        return new RecordSchema(
            key: 'animations',
            entryNoun: 'animation',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/Data/animations.php',
            fields: $fields,
            labelKey: 'name',
            identityKey: 'id',
            // A numeric identity: a new animation takes the next free number.
            blank: ['id' => 1, 'name' => 'New Animation'],
            // The caster effect's start is offered once there is a caster effect, or a start authored for one.
            fieldsFor: static function (array $row) use ($fields, $anchor, $legacy, $flashStep, $flashStepMovements): array {
                $own = isset($row['sourceEffect']) || array_key_exists('sourceEffectAnchor', $row)
                    ? [...array_slice($fields, 0, 4), $anchor, ...array_slice($fields, 4)] : $fields;
                if (in_array($row['movement'] ?? null, $flashStepMovements, true) || isset($row['flashStep'])) {
                    $own = [...$own, ...$flashStep];
                }

                return array_key_exists('frames', $row) || array_key_exists('cues', $row) ? [...$own, ...$legacy] : $own;
            },
            saveCheck: self::checkAnimations(...),
            prepareEdit: static function (array $draft, string $field) use ($flashStepMovements): array {
                if ($field === 'movement' && !in_array($draft['movement'] ?? null, $flashStepMovements, true)) {
                    unset($draft['flashStep']);
                }
                if ($field === 'flashStep.wake.image' && !isset($draft['flashStep']['wake']['image'])) {
                    unset($draft['flashStep']['wake']);
                }

                return $draft;
            },
        );
    }

    /**
     * Why the Engine could not read the animations as they would be saved, or null when it can: each entry
     * through its own Animation reader, the caster effect's start included.
     *
     * @param array<array-key, mixed> $whole The animations, as they would be saved.
     */
    public static function checkAnimations(array $whole, string $projectRoot): ?string
    {
        $effects = new EffectTimelineLibrary($projectRoot . '/assets');
        foreach ($whole as $index => $entry) {
            try {
                $animation = Animation::fromArray(is_array($entry) ? $entry : []);
                if ($animation->targetImpactSeconds !== null && $animation->targetEffect !== null) {
                    foreach (EffectPresentation::cases() as $presentation) {
                        BattleCommandTimeline::assertSharedTargetImpactOwner($effects->load($animation->targetEffect, true, $presentation));
                    }
                }
            } catch (\InvalidArgumentException|\ValueError|\TypeError $error) {
                // Animations are numbered by their own id, which their position need not match.
                $id = is_array($entry) && (is_int($entry['id'] ?? null) || is_string($entry['id'] ?? null)) ? $entry['id'] : intval($index) + 1;
                $name = is_array($entry) && is_string($entry['name'] ?? null) ? sprintf(' "%s"', $entry['name']) : '';

                return sprintf('Animation %s%s could not be read as it would be saved: %s', $id, $name, $error->getMessage());
            }
        }

        return null;
    }

    private static function troops(?ScriptCommandCatalog $commands): RecordSchema
    {
        return new RecordSchema(
            key: 'troops',
            entryNoun: 'troop',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/Data/troops.php',
            fields: [
                new RecordField('name', 'Name'),
                new RecordField(
                    'escapePolicy',
                    'Escape Policy',
                    options: ['allowed', 'forbidden'],
                    removeWhenEmpty: true,
                ),
                // The engine's battle-entry rules match a troop's explicit
                // classification; omission remains ordinary, so browsing
                // never forces the key into older data.
                new RecordField(
                    'classification',
                    'Classification',
                    options: ['ordinary', 'boss'],
                    removeWhenEmpty: true,
                    displayDefault: 'ordinary',
                ),
                // A troop's own battle music (a boss theme) outranks the
                // project's battle theme; left unset, the battle plays that.
                new RecordField(
                    'bgm',
                    'Battle Music',
                    removeWhenEmpty: true,
                    reference: 'bgm',
                    allowsNone: true,
                    displayDefault: 'Project battle theme',
                ),
            ],
            labelKey: 'name',
            identityKey: 'name',
            // A new troop starts empty, as in RPG Maker: its members are
            // chosen from the project's own enemies, never assumed.
            blank: [
                'name' => 'New Troop',
                'enemies' => [],
            ],
            subList: new RecordSubList(
                key: 'enemies',
                prefix: 'member',
                singular: 'member',
                fields: [
                    RecordField::reference('enemy', 'Enemy', 'enemies'),
                    new RecordField('position.0', 'X', InputControlType::INTEGER),
                    new RecordField('position.1', 'Y', InputControlType::INTEGER),
                    new RecordField('battlePosition', 'Logical Row, Lane', codec: RecordFieldCodec::BATTLE_POSITION,
                        removeWhenEmpty: true, displayDefault: '(front row, distinct lane)'),
                    // The graphical battle's own placement: the column its feet stand on and how far back
                    // from any arena ground's near edge, and its contain limits; never the terminal position above.
                    // Without one the battle arranges the member beside the others.
                    new RecordField('graphicalPlacement', 'Battle Placement', codec: RecordFieldCodec::STAGE_SLOT, removeWhenEmpty: true,
                        displayDefault: '(arranged by the battle)'),
                    // Damage cannot take the member below this share of its HP, so an event page can end the
                    // fight first (a concession); 0 lets it be knocked out.
                    new RecordField('knockoutFloorPercent', 'Cannot Fall Below HP %', InputControlType::INTEGER, removeWhenEmpty: true),
                ],
                // The enemy is chosen when a member is added (TroopAuthoring).
                blank: ['enemy' => '', 'position' => [15, 7]],
                // Event pages name members by index; they follow a member that moves.
                remapIndexReferences: static fn(array $troop, Closure $map): array => TroopEventPageContract::remapMembers($troop, $map, $commands),
            ),
            subLists: [self::troopEventPageList($commands)],
            // The Engine reads event pages when a battle starts; a page it would refuse is refused here.
            saveCheck: static fn(array $troops, string $root): ?string => TroopEventPageContract::checkTroops($troops, $root, $commands)
                ?? TroopLogicalFormationContract::checkTroops($troops, $root),
        );
    }

    /**
     * A troop's battle event pages, the Engine's BattleEventPage: when each
     * runs over the paused battle and the battle commands it runs. Every
     * given condition must hold; members are chosen from the troop itself.
     */
    private static function troopEventPageList(?ScriptCommandCatalog $commands): RecordSubList
    {
        return new RecordSubList(
            key: 'events',
            prefix: 'page',
            singular: 'event page',
            fields: [
                new RecordField('name', 'Name', removeWhenEmpty: true),
                new RecordField('span', 'Span', options: array_map(static fn(BattleEventSpan $span): string => $span->value, BattleEventSpan::cases())),
                // 0 or blank leaves a condition out.
                new RecordField('conditions.turn', 'Turn', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('conditions.turnEvery', 'Then Every N Turns', InputControlType::INTEGER, removeWhenEmpty: true),
                RecordField::troopMember('conditions.enemy', 'Enemy', required: false),
                new RecordField('conditions.enemyHpPercent', 'Enemy HP At Or Below %', InputControlType::INTEGER, removeWhenEmpty: true),
                RecordField::reference('conditions.actor', 'Party Member', 'actor_ids', allowsNone: true),
                new RecordField('conditions.actorHpPercent', 'Party Member HP At Or Below %', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('conditions.world', 'World Conditions', removeWhenEmpty: true, codec: RecordFieldCodec::CONDITIONS),
            ],
            // A new page opens the battle, as RPG Maker's first page does; its commands are added in its frame.
            blank: ['span' => BattleEventSpan::BATTLE->value, 'conditions' => ['turn' => 1], 'commands' => []],
            commandArms: ['commands' => 'Commands'],
            heading: 'Event Pages',
            removeWhenEmpty: true,
            armCommandList: self::eventCommandList('commands', scope: EventExecutionScope::BATTLE, commands: $commands),
        );
    }

    /**
     * Battle-entry rules — `assets/Data/battle-entry-rules.php`, the file the
     * engine's `BattleEntryRuleCatalog` hydrates. Fully editable.
     *
     * The file returns a `rules` list. Each ordered rule carries a required
     * unique stable id, an optional integer priority (the runtime defaults
     * to 0), an optional `ordinary`/`boss` classification (the runtime
     * defaults to ordinary), required non-empty actor predicates, optional
     * shared world conditions, required non-empty typed effects, and
     * optional durable writes the runtime restricts to its reversible
     * transactional vocabulary. Rules run in priority then declaration
     * order; this surface authors the schema and never applies it.
     *
     * @return RecordSchema
     */
    private static function battleEntryRules(): RecordSchema
    {
        return new RecordSchema(
            key: 'battle_entry_rules',
            entryNoun: 'battle entry rule',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/Data/battle-entry-rules.php',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField(
                    'priority',
                    'Priority',
                    InputControlType::INTEGER,
                    removeWhenEmpty: true,
                    displayDefault: '0',
                ),
                new RecordField(
                    'classification',
                    'Classification',
                    options: ['ordinary', 'boss'],
                    removeWhenEmpty: true,
                    displayDefault: 'ordinary',
                ),
                // Required and non-empty at runtime: the key never drops, so
                // an emptied list stays visible and fails validation instead
                // of vanishing.
                new RecordField('actors', 'Actor Predicates', codec: RecordFieldCodec::ACTOR_PREDICATES),
                new RecordField('conditions', 'Conditions', removeWhenEmpty: true, codec: RecordFieldCodec::CONDITIONS),
                new RecordField(
                    'writes',
                    'World Writes',
                    removeWhenEmpty: true,
                    codec: RecordFieldCodec::WORLD_WRITES,
                    writeTypes: ['switch', 'event', 'variable'],
                ),
            ],
            labelKey: 'id',
            identityKey: 'id',
            blank: [
                'id' => 'new-rule',
                // Both required lists start visibly incomplete: validation
                // names them until the author fills them in, which beats a
                // half-authored placeholder that reads as finished.
                'actors' => [],
                'effects' => [
                    ['type' => 'stat_stage', 'actor' => '', 'stat' => 'attack', 'delta' => 1],
                ],
            ],
            projection: new KeyedListProjection('rules'),
            subList: new RecordSubList(
                key: 'effects',
                prefix: 'effect',
                singular: 'effect',
                fields: [
                    new RecordField('type', 'Type', options: ['stat_stage']),
                    RecordField::reference('actor', 'Actor', 'actor_ids'),
                    new RecordField('stat', 'Stat', options: Character::buffableStats()),
                    new RecordField('delta', 'Delta', InputControlType::INTEGER),
                ],
                blank: ['type' => 'stat_stage', 'actor' => '', 'stat' => 'attack', 'delta' => 1],
            ),
        );
    }

    /** A skill's or item's Effect Scale, bounded and defaulted by the Engine's animation binding. */
    private static function animationScaleField(): RecordField
    {
        return new RecordField('animationScale', 'Effect Scale', InputControlType::FLOAT, removeWhenEmpty: true,
            displayDefault: (string) EffectScale::DEFAULT);
    }

    /**
     * Consumables and key items: one record per numbered file under
     * `assets/Data/Items`, in the form the Engine's ItemRecord reads, with
     * whom an item reaches, when, its effects and its animation.
     *
     * @return RecordSchema
     */
    private static function items(): RecordSchema
    {
        $enumValues = static fn(array $cases): array => array_map(static fn(\BackedEnum $case): string => strval($case->value), $cases);

        return new RecordSchema(
            key: 'items',
            entryNoun: 'item',
            storage: RecordStorage::DIRECTORY,
            relativePath: 'assets/Data/' . ItemCatalog::DIRECTORIES[0],
            fields: [
                ...self::inventoryFields(),
                new RecordField('scope.side', 'Scope Side', options: $enumValues(ItemScopeSide::cases()), removeWhenEmpty: true, displayDefault: ItemScopeSide::NONE->value),
                new RecordField('scope.number', 'Scope Number', options: $enumValues(ItemScopeNumber::cases()), removeWhenEmpty: true, displayDefault: ItemScopeNumber::ONE->value),
                new RecordField('scope.status', 'Scope Status', options: $enumValues(ItemScopeStatus::cases()), removeWhenEmpty: true, displayDefault: ItemScopeStatus::ALIVE->value),
                new RecordField('scope.randomNumber', 'Random Targets', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '1'),
                new RecordField('occasion', 'Occasion', options: $enumValues(Occasion::cases()), removeWhenEmpty: true, displayDefault: Occasion::ALWAYS->value),
                new RecordField(
                    'animationId',
                    'Animation',
                    InputControlType::INTEGER,
                    reference: 'animation_ids',
                    removeWhenEmpty: true,
                    allowsNone: true,
                    displayDefault: '(None)',
                ),
                // How large the bound animation's target effect plays: one timeline serves every grade of a spell.
                self::animationScaleField(),
            ],
            labelKey: 'name',
            identityKey: 'id',
            subList: new RecordSubList(
                key: 'effects',
                prefix: 'effect',
                singular: 'effect',
                fields: [
                    new RecordField('type', 'Type', options: array_keys(ItemRecord::EFFECTS)),
                    new RecordField('name', 'Name'),
                    new RecordField('description', 'Description'),
                ],
                blank: ['type' => 'hp_recovery', 'name' => 'Recover HP', 'description' => 'Recovers HP', 'value' => 50, 'successRate' => 1.0],
                variants: array_map(static fn(string $type): array => match ($type) {
                    'remove_state' => [new RecordField('stateIds', 'States', reference: 'states', codec: RecordFieldCodec::CSV_LIST)],
                    'add_state' => [RecordField::reference('stateId', 'State', 'states'),
                        new RecordField('chancePercent', 'Chance %', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '100'),
                        new RecordField('guaranteed', 'Guaranteed', InputControlType::BOOLEAN, removeWhenEmpty: true, displayDefault: 'false')],
                    default => [
                        new RecordField('value', 'Value', InputControlType::INTEGER),
                        new RecordField('successRate', 'Success Rate', InputControlType::FLOAT),
                        new RecordField('valueBasis', 'Value Basis', options: $enumValues(ValueBasis::cases()), removeWhenEmpty: true, displayDefault: ValueBasis::ACTUAL->value),
                    ],
                }, array_combine(array_keys(ItemRecord::EFFECTS), array_keys(ItemRecord::EFFECTS))),
                variantKey: 'type',
                removeWhenEmpty: true,
            ),
            makeBlank: static fn(string $name): array => [
                'kind' => 'item',
                'id' => self::inventoryDefinitionId('item', $name),
                'name' => $name,
                'description' => 'What it does.',
                'icon' => '✨',
                'price' => 0,
            ],
            recordClass: InventoryItem::class,
            numberedFiles: true,
        );
    }

    /**
     * Weapons: one record per numbered file under `assets/Data/Weapons`.
     *
     * @return RecordSchema
     */
    private static function weapons(): RecordSchema
    {
        return new RecordSchema(
            key: 'weapons',
            entryNoun: 'weapon',
            storage: RecordStorage::DIRECTORY,
            relativePath: 'assets/Data/' . ItemCatalog::DIRECTORIES[1],
            fields: self::equipmentFields(EquipmentSlotType::WEAPON, [
                new RecordField(
                    'equipmentType',
                    'Equipment Type',
                    options: array_map(static fn(WeaponType $type): string => $type->value, WeaponType::cases()),
                    removeWhenEmpty: true,
                ),
                ...self::parameterChangeFields(),
            ]),
            labelKey: 'name',
            identityKey: 'id',
            makeBlank: static fn(string $name): array => [
                'kind' => 'weapon',
                'id' => self::inventoryDefinitionId('equipment', $name),
                'name' => $name,
                'description' => 'What it does.',
                'icon' => '🗡',
                'price' => 0,
                'equipmentType' => WeaponType::SWORD->value,
                'parameterChanges' => ['attack' => 1],
            ],
            recordClass: InventoryItem::class,
            numberedFiles: true,
        );
    }

    /**
     * Armors and accessories: one record per numbered file under
     * `assets/Data/Armors`. An accessory has no equipment type.
     *
     * @return RecordSchema
     */
    private static function armors(): RecordSchema
    {
        $kind = new RecordField('kind', 'Kind', options: ['armor', 'accessory']);
        $type = new RecordField(
            'equipmentType',
            'Equipment Type',
            options: array_map(static fn(ArmorType $type): string => $type->value, ArmorType::cases()),
            removeWhenEmpty: true,
        );
        $fields = static fn(bool $isAccessory): array => [
            $kind,
            ...self::equipmentFields($isAccessory ? EquipmentSlotType::ACCESSORY : EquipmentSlotType::BODY, [
                ...($isAccessory ? [] : [$type]),
                ...self::parameterChangeFields(),
            ]),
        ];

        return new RecordSchema(
            key: 'armors',
            entryNoun: 'armor',
            storage: RecordStorage::DIRECTORY,
            relativePath: 'assets/Data/' . ItemCatalog::DIRECTORIES[2],
            fields: $fields(false),
            labelKey: 'name',
            identityKey: 'id',
            makeBlank: static fn(string $name): array => [
                'kind' => 'armor',
                'id' => self::inventoryDefinitionId('equipment', $name),
                'name' => $name,
                'description' => 'What it protects against.',
                'icon' => '🛡',
                'price' => 0,
                'equipmentType' => ArmorType::GENERAL_ARMOR->value,
                'parameterChanges' => ['defence' => 1],
            ],
            fieldsFor: static fn(array $row): array => $fields(strval($row['kind'] ?? 'armor') === 'accessory'),
            recordClass: InventoryItem::class,
            numberedFiles: true,
        );
    }
    /**
     * Knowledge subjects — the `subjects` list of
     * `assets/Data/knowledge.php`.
     *
     * The file holds several lists and the vocabularies they share, so this
     * category edits one of them and writes the rest back exactly as it
     * read them.
     *
     * A subject is anything the party can come to know: a creature, a
     * person, a place, a practice. Nothing here requires an enemy -- a
     * subject the party never fights is an ordinary record, and defeat is
     * not the only outcome a record can have.
     *
     * @return RecordSchema
     */
    private static function knowledgeSubjects(): RecordSchema
    {
        return new RecordSchema(
            key: 'knowledge_subjects',
            entryNoun: 'knowledge subject',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/Data/knowledge.php',
            fields: [
                new RecordField('id', 'Id'),
                // The project names its own kinds of record; the picker
                // offers what it has declared.
                RecordField::reference('recordType', 'Record Type', 'knowledge_record_types'),
                new RecordField('displayName', 'Display Name'),
                new RecordField('quickCard', 'Quick Card'),
                new RecordField('deepCard', 'Deep Card', removeWhenEmpty: true),
                new RecordField('family', 'Family', removeWhenEmpty: true),
                new RecordField('species', 'Species', removeWhenEmpty: true),
                new RecordField('tags', 'Tags', codec: RecordFieldCodec::CSV_LIST, removeWhenEmpty: true),
                new RecordField('habitats', 'Habitats', codec: RecordFieldCodec::CSV_LIST, removeWhenEmpty: true),
                new RecordField('observations', 'Observations', codec: RecordFieldCodec::CSV_LIST, removeWhenEmpty: true),
                new RecordField('displayOrder', 'Display Order', InputControlType::INTEGER, step: 10),
                // A summon met in battle: its record reads that summon's
                // Summon Info rather than a copy of it.
                new RecordField('summon', 'Summon', removeWhenEmpty: true, reference: 'summons', allowsNone: true, displayDefault: '(none)'),
                // A subject the party has not met yet is authored, but not
                // listed, until something discovers it.
                RecordField::boolean('hidden', 'Hidden Until Discovered'),
            ],
            labelKey: 'displayName',
            identityKey: 'id',
            blank: [
                'id' => 'subject.new-subject',
                'recordType' => '',
                'displayName' => 'New Subject',
                'quickCard' => 'What is known about it at a glance.',
                'displayOrder' => 0,
            ],
            subList: new RecordSubList(
                key: 'relationships',
                prefix: 'relationship',
                singular: 'relationship',
                fields: [
                    new RecordField('type', 'Type'),
                    RecordField::reference('subject', 'Related Subject', 'knowledge_subjects'),
                ],
                blank: ['type' => 'related', 'subject' => ''],
            ),
            projection: new KeyedListProjection('subjects'),
        );
    }

    /**
     * Knowledge reports — the `reports` list of `assets/Data/knowledge.php`.
     *
     * A report is a claim about a subject that the party can unlock, amend,
     * withdraw or supersede, and one report may disagree with others.
     *
     * @return RecordSchema
     */
    private static function knowledgeReports(): RecordSchema
    {
        return new RecordSchema(
            key: 'knowledge_reports',
            entryNoun: 'knowledge report',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/Data/knowledge.php',
            fields: [
                new RecordField('id', 'Id'),
                RecordField::reference('subject', 'Subject', 'knowledge_subjects'),
                new RecordField('title', 'Title'),
                new RecordField('summary', 'Summary'),
                new RecordField('details', 'Details', removeWhenEmpty: true),
                new RecordField('displayOrder', 'Display Order', InputControlType::INTEGER, step: 10),
            ],
            labelKey: 'title',
            identityKey: 'id',
            blank: [
                'id' => 'report.new-report',
                'subject' => '',
                'title' => 'New Report',
                'summary' => 'What it claims.',
                'displayOrder' => 0,
            ],
            // A disagreement names another report, so it is picked from the
            // ones the project has rather than spelled into a list.
            subList: new RecordSubList(
                key: 'disagreesWith',
                prefix: 'disagreement',
                singular: 'disagreement',
                fields: [
                    RecordField::reference('report', 'Disagrees With', 'knowledge_reports'),
                ],
                blank: ['report' => ''],
            ),
            projection: new KnowledgeReportProjection(),
        );
    }

    /**
     * Knowledge record types — the `recordTypes` list of the catalogue.
     *
     * The kinds of record a project declares, and the only kinds a subject
     * can be, each with the label players see it called.
     *
     * @return RecordSchema
     */
    private static function knowledgeRecordTypes(): RecordSchema
    {
        return new RecordSchema(
            key: 'knowledge_record_types',
            entryNoun: 'record type',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/Data/knowledge.php',
            fields: [
                new RecordField('type', 'Record Type'),
                // What players see the kind called; without one they see its id.
                new RecordField('label', 'Label'),
            ],
            labelKey: 'type',
            identityKey: 'type',
            blank: ['type' => 'new-record-type', 'label' => ''],
            projection: new KnowledgeRecordTypeProjection(),
        );
    }

    /**
     * Knowledge enemy mappings — the `enemyMappings` map of the catalogue.
     *
     * Which subject an enemy is a record of, for the subjects that are
     * fought. Both sides are picked.
     *
     * @return RecordSchema
     */
    private static function knowledgeEnemyMappings(): RecordSchema
    {
        return new RecordSchema(
            key: 'knowledge_enemy_mappings',
            entryNoun: 'enemy mapping',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/Data/knowledge.php',
            fields: [
                RecordField::reference('enemy', 'Enemy', 'enemies'),
                RecordField::reference('subject', 'Knowledge Subject', 'knowledge_subjects'),
            ],
            identityKey: null,
            // The runtime refuses a mapping whose subject is not a stable
            // id, so a new one starts as a placeholder pair the catalogue
            // still loads and validation immediately asks to be filled in,
            // rather than as blanks that could not be written at all.
            blank: ['enemy' => 'New Enemy', 'subject' => 'subject.unassigned'],
            projection: new KnowledgeEnemyMappingProjection(),
            labelFor: static fn(array $row): string => sprintf(
                '%s · %s',
                trim(strval($row['enemy'] ?? '')) ?: '(no enemy)',
                trim(strval($row['subject'] ?? '')) ?: '(no subject)',
            ),
        );
    }

    /**
     * Permanent growth — `assets/Data/permanent-growth.php`.
     *
     * The reusable definitions a permanent stat increase is granted from. The
     * increases a party has actually *earned* live in a save's
     * `PermanentGrowthLedger`, and are not authored here: at this engine head
     * only runtime API grants growth, so a project defines what a grant would
     * be and the game decides when one happens.
     *
     * @return RecordSchema
     */
    private static function permanentGrowth(): RecordSchema
    {
        return new RecordSchema(
            key: 'permanent_growth',
            entryNoun: 'permanent growth definition',
            storage: RecordStorage::LIST_FILE,
            relativePath: PermanentGrowthCatalog::RELATIVE_PATH,
            fields: [
                new RecordField('id', 'Id'),
                // A project's own name for it, kept in the metadata the
                // engine reserves for exactly that: the runtime compares
                // definitions by their contract, so a label is never part of
                // what makes two grants the same.
                new RecordField('metadata.label', 'Label', removeWhenEmpty: true),
                new RecordField(
                    'stat',
                    'Stat',
                    options: ActorStatPreview::statKeys(),
                ),
                // Growth can be a loss. The runtime stores a signed integer
                // and adds it, so a curse is the same contract as a blessing.
                new RecordField('amount', 'Amount', InputControlType::INTEGER),
                // Provenance is deliberately generic in the runtime: it does
                // not know what kinds of thing a project grants growth from,
                // and neither does the editor.
                new RecordField('sourceType', 'Source Type', displayDefault: 'what kind of thing granted it'),
                new RecordField('sourceId', 'Source Id', displayDefault: 'which one of them'),
                new RecordField('metadata.note', 'Note', removeWhenEmpty: true),
                // The runtime carries whatever metadata a project puts on a
                // grant, so label and note are conveniences over a surface
                // that can hold the rest of it.
                new RecordField(
                    'metadata',
                    'Metadata',
                    codec: RecordFieldCodec::KEY_VALUES,
                    removeWhenEmpty: true,
                    displayDefault: 'name=value, name=value',
                ),
            ],
            labelKey: 'metadata.label',
            identityKey: 'id',
            blank: [
                'id' => 'growth.new-growth',
                'stat' => 'maxHp',
                'amount' => 1,
                'sourceType' => 'event',
                'sourceId' => '',
                'metadata' => ['label' => 'New Permanent Growth'],
            ],
        );
    }

    /**
     * Optimize weights — the four weight scopes of the policy file.
     *
     * @return RecordSchema
     */
    private static function optimizeWeights(): RecordSchema
    {
        $weights = array_map(
            static fn(string $key): RecordField => new RecordField(
                'weights.' . $key,
                '  ' . $key,
                InputControlType::INTEGER,
                removeWhenEmpty: true,
                displayDefault: 'not weighed',
            ),
            EquipmentOptimizationPolicy::weightKeys(),
        );
        $scope = new RecordField('scope', 'Scope', options: OptimizationWeightProjection::SCOPES);
        $role = RecordField::reference('role', 'Role', 'classes');
        $slot = new RecordField('slot', 'Slot', options: EquipmentOptimizationPolicy::slotKeys());

        return new RecordSchema(
            key: 'optimize_weights',
            entryNoun: 'weight vector',
            storage: RecordStorage::LIST_FILE,
            relativePath: EquipmentOptimizationPolicy::RELATIVE_PATH,
            fields: [$scope, $role, $slot, ...$weights],
            identityKey: null,
            blank: ['scope' => 'base', 'weights' => []],
            projection: new OptimizationWeightProjection(),
            // A vector narrowed to a role does not ask which slot, and the
            // base vector asks neither.
            fieldsFor: static fn(array $row): array => match (strval($row['scope'] ?? 'base')) {
                'role' => [$scope, $role, ...$weights],
                'slot' => [$scope, $slot, ...$weights],
                'role+slot' => [$scope, $role, $slot, ...$weights],
                default => [$scope, ...$weights],
            },
            labelFor: static function (array $row): string {
                $narrowed = array_values(array_filter([
                    trim(strval($row['role'] ?? '')),
                    trim(strval($row['slot'] ?? '')),
                ], static fn(string $part): bool => $part !== ''));

                return match (strval($row['scope'] ?? 'base')) {
                    'role', 'slot', 'role+slot' => implode(' · ', $narrowed) ?: 'Unnarrowed',
                    default => 'Every role and slot',
                };
            },
        );
    }

    /**
     * Optimize outcomes — what an element or a special property is worth.
     *
     * @return RecordSchema
     */
    private static function optimizeOutcomes(): RecordSchema
    {
        $kind = new RecordField('kind', 'Kind', options: OptimizationOutcomeProjection::KINDS);
        $element = RecordField::reference('element', 'Element', 'elements_or_any');
        $outcome = new RecordField('outcome', 'Outcome', options: EquipmentOptimizationPolicy::OUTCOMES);
        $property = RecordField::reference('property', 'Special Property', 'equipment_special_properties');
        $weight = new RecordField('weight', 'Weight', InputControlType::INTEGER);
        // A name the runtime's own lookups can never compose is shown rather
        // than dropped: the file belongs to the project.
        $name = new RecordField('name', 'Authored Name', isReadOnly: true);

        return new RecordSchema(
            key: 'optimize_outcomes',
            entryNoun: 'outcome weight',
            storage: RecordStorage::LIST_FILE,
            relativePath: EquipmentOptimizationPolicy::RELATIVE_PATH,
            fields: [$kind, $element, $outcome, $property, $weight],
            identityKey: null,
            // A new weight starts at the wildcard, which composes a name the
            // runtime really looks up whatever elements the project has, so
            // an author who has not chosen yet still has a record to keep.
            blank: [
                'kind' => 'defence',
                'element' => EquipmentOptimizationPolicy::ANY_ELEMENT,
                'outcome' => 'resist',
                'weight' => 0,
            ],
            projection: new OptimizationOutcomeProjection(),
            fieldsFor: static fn(array $row): array => match (strval($row['kind'] ?? 'other')) {
                'offence' => [$kind, $element, $weight],
                'defence' => [$kind, $element, $outcome, $weight],
                'special' => [$kind, $property, $weight],
                default => [$kind, $name, $weight],
            },
            labelFor: static function (array $row): string {
                $element = trim(strval($row['element'] ?? ''));
                $element = $element === EquipmentOptimizationPolicy::ANY_ELEMENT ? 'any element' : $element;

                return match (strval($row['kind'] ?? 'other')) {
                    'offence' => sprintf('Dealing %s', $element ?: '?'),
                    'defence' => sprintf('%s to %s', ucfirst(trim(strval($row['outcome'] ?? '?'))), $element ?: '?'),
                    'special' => trim(strval($row['property'] ?? '')) ?: '(no property)',
                    default => trim(strval($row['name'] ?? '')) ?: '(unnamed)',
                };
            },
        );
    }

    /**
     * Optimize exclusions — what automatic selection may not take.
     *
     * @return RecordSchema
     */
    private static function optimizeExclusions(): RecordSchema
    {
        $kind = new RecordField('kind', 'Kind', options: array_keys(OptimizationExclusionProjection::KEYS));
        $references = [
            'definition' => RecordField::reference('value', 'Item', 'inventory'),
            'availability' => RecordField::reference('value', 'Availability', 'equipment_availabilities'),
            'acquisition' => RecordField::reference('value', 'Acquisition Policy', 'equipment_acquisition_policies'),
        ];

        return new RecordSchema(
            key: 'optimize_exclusions',
            entryNoun: 'exclusion',
            storage: RecordStorage::LIST_FILE,
            relativePath: EquipmentOptimizationPolicy::RELATIVE_PATH,
            fields: [$kind, ...array_values($references)],
            identityKey: null,
            blank: ['kind' => 'definition', 'value' => ''],
            projection: new OptimizationExclusionProjection(),
            // One exclusion excludes one thing, and what it is picked from
            // depends on which kind of thing that is.
            fieldsFor: static fn(array $row): array => [
                $kind,
                $references[strval($row['kind'] ?? '')] ?? $references['definition'],
            ],
            labelFor: static fn(array $row): string => sprintf(
                '%s · %s',
                trim(strval($row['value'] ?? '')) ?: '(nothing)',
                strval($row['kind'] ?? ''),
            ),
        );
    }

    /**
     * System — `assets/Data/system.php`, one map the engine reads at start:
     * the title, starting gold, party, inventory and position, battle
     * settings, progression rules and the dash. Its elements are the Types category's. The file is the category's one record,
     * only ever edited. The starting party and inventory are lists of their
     * own; a party member is a bare actor id, as the file authors it.
     *
     * @return RecordSchema
     */
    private static function system(): RecordSchema
    {
        return new RecordSchema(
            key: 'system',
            entryNoun: 'system settings',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/Data/system.php',
            fields: [
                new RecordField('title', 'Title'),
                new RecordField('currency.amount', 'Starting Gold', InputControlType::INTEGER),
                RecordField::reference('startingPositions.player.destinationMap', 'Start Map', 'maps'),
                new RecordField('startingPositions.player.spawnPoint.x', 'Start X', InputControlType::INTEGER),
                new RecordField('startingPositions.player.spawnPoint.y', 'Start Y', InputControlType::INTEGER),
                new RecordField(
                    'startingPositions.player.spawnSprite.0',
                    'Start Facing',
                    options: array_map(static fn(MovementHeading $heading): string => $heading->value, MovementHeading::cases()),
                ),
                new RecordField(
                    'battle.engine',
                    'Battle Engine',
                    options: array_map(static fn(BattleEngineType $engine): string => $engine->value, BattleEngineType::cases()),
                ),
                new RecordField('battle.partySize', 'Battle Party Size (1–8)', InputControlType::INTEGER, displayDefault: '3'),
                new RecordField('battle.opening.preemptiveChancePercent', 'Preemptive Chance %', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('battle.opening.ambushChancePercent', 'Ambush Chance %', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('battle.activeTime.mode', 'Time Gauge Mode', options: ['wait']),
                new RecordField('battle.activeTime.baseFillRate', 'Time Gauge Fill Rate', InputControlType::INTEGER),
                new RecordField('battle.activeTime.speedFactorPercent', 'Time Gauge Speed Factor %', InputControlType::INTEGER),
                new RecordField('battle.activeTime.openingVariance', 'Time Gauge Opening Variance', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('battle.activeTime.openingSpeedFactorPercent', 'Time Gauge Opening Speed %', InputControlType::INTEGER, removeWhenEmpty: true),
                // The Engine's ProgressionSettings: what a level gained does to current HP and MP.
                new RecordField(
                    'progression.' . ProgressionSettings::LEVEL_UP_RECOVERY,
                    'Level Up HP/MP',
                    options: array_map(static fn(LevelUpRecovery $mode): string => $mode->value, LevelUpRecovery::cases()),
                    displayDefault: LevelUpRecovery::FULL->value,
                ),
                // The Engine's DashSettings: whether the player may dash, as RPG Maker's dash, and how much faster.
                // A map turns it off in its own Inspector (Disable Dashing).
                RecordField::boolean('dash.' . DashSettings::ENABLED, 'Dash', displayDefault: 'false'),
                new RecordField('dash.' . DashSettings::SPEED_MULTIPLIER, 'Dash Speed Multiplier', InputControlType::FLOAT,
                    removeWhenEmpty: true, displayDefault: InputControl::formatFloat(DashSettings::DEFAULT_SPEED_MULTIPLIER)),
                new RecordField('dash.' . DashSettings::CONDITIONS, 'Dash Unlock Conditions',
                    codec: RecordFieldCodec::CONDITIONS, removeWhenEmpty: true),
                // Test settings, as RPG Maker keeps its Battle Test: normal play never reads them.
                new RecordField(ProjectBattleTest::SYSTEM_KEY, 'Battle Test', removeWhenEmpty: true, codec: RecordFieldCodec::BATTLE_TEST),
            ],
            labelKey: 'title',
            identityKey: null,
            // The keys System owns; its elements are the Types category's.
            projection: new WholeFileProjection(['title', 'currency', 'startingPositions', 'startingParty', 'startingInventory', 'battle', 'progression', DashSettings::KEY, ProjectBattleTest::SYSTEM_KEY]),
            subLists: [
                new RecordSubList(
                    key: 'startingParty',
                    prefix: 'member',
                    singular: 'party member',
                    fields: [RecordField::reference('actor', 'Actor', 'actor_ids')],
                    blank: ['actor' => ''],
                    heading: 'Starting Party',
                    scalarKey: 'actor',
                ),
                new RecordSubList(
                    key: 'startingInventory',
                    prefix: 'stock',
                    singular: 'starting item',
                    fields: [
                        RecordField::reference('item', 'Item', 'inventory'),
                        new RecordField('quantity', 'Quantity', InputControlType::INTEGER),
                    ],
                    blank: ['item' => '', 'quantity' => 1],
                    heading: 'Starting Inventory',
                ),
            ],
        );
    }

    /**
     * Quests — `assets/Data/quests.php`, as the engine's `Quest::fromArray`
     * reads it. A quest's id is its name's slug and follows a rename while
     * nothing refers to it (the workspace knows what does). Objectives are
     * its own list; the target an objective is picked from follows its type.
     * Reward items are a second list, each a bare item name until it is given
     * a quantity, the two forms the engine reads.
     *
     * @return RecordSchema
     */
    private static function quests(): RecordSchema
    {
        $objectiveFields = static fn(?string $reference): array => [
            $reference === null
                ? new RecordField('target', 'Target')
                : RecordField::reference('target', 'Target', $reference),
            new RecordField('quantity', 'Quantity', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('description', 'Text', removeWhenEmpty: true),
            new RecordField('revealedDescription', 'Revealed', removeWhenEmpty: true),
            new RecordField('revealConditions', 'Reveal When', removeWhenEmpty: true, codec: RecordFieldCodec::CONDITIONS),
        ];
        $variants = [];

        foreach (QuestObjectiveType::cases() as $type) {
            $variants[$type->value] = $objectiveFields(match ($type) {
                // Collecting is not limited to consumables: a quest may ask
                // for a weapon or a piece of armor, and the runtime resolves
                // all three from one catalogue.
                QuestObjectiveType::COLLECT => 'inventory',
                QuestObjectiveType::DEFEAT => 'enemies',
                QuestObjectiveType::REACH_MAP => 'maps',
                QuestObjectiveType::TALK_TO => 'actors',
                default => null,
            });
        }

        return new RecordSchema(
            key: 'quests',
            entryNoun: 'quest',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/Data/quests.php',
            fields: [
                new RecordField('id', 'Id', isReadOnly: true),
                new RecordField('name', 'Name'),
                new RecordField('description', 'Description'),
                new RecordField('giver', 'Giver'),
                RecordField::boolean('optional', 'Optional'),
                new RecordField('rewards.gold', 'Reward Gold', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('rewards.experience', 'Reward EXP', InputControlType::INTEGER, removeWhenEmpty: true),
                // Mastery points (SP) every travelling member earns with the EXP.
                new RecordField('rewards.skillPoints', 'Reward SP', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('prerequisites', 'Prereqs', removeWhenEmpty: true, codec: RecordFieldCodec::CONDITIONS),
            ],
            labelKey: 'name',
            identityKey: 'id',
            blank: [
                'id' => 'new-quest',
                'name' => 'New Quest',
                'description' => '',
                'objectives' => [['type' => QuestObjectiveType::TALK_TO->value, 'target' => 'New Target']],
            ],
            subList: new RecordSubList(
                key: 'objectives',
                prefix: 'objective',
                singular: 'objective',
                fields: [
                    new RecordField(
                        'type',
                        'Type',
                        options: array_map(static fn(QuestObjectiveType $type): string => $type->value, QuestObjectiveType::cases()),
                    ),
                ],
                blank: ['type' => QuestObjectiveType::TALK_TO->value, 'target' => 'New Target'],
                variants: $variants,
                variantKey: 'type',
                nestedLists: ['*' => self::questWaymarks('waymarks', 'waymark', 'waymark', 'Waymarks')],
            ),
            subLists: [
                // Where the quest starts, shown while it can start, so the player is led to its giver.
                self::questWaymarks('startWaymarks', 'startWaymark', 'start waymark', 'Start Waymarks'),
                new RecordSubList(
                    key: 'rewards.items',
                    prefix: 'reward',
                    singular: 'reward item',
                    fields: [
                        RecordField::reference('item', 'Item', 'inventory'),
                        new RecordField('quantity', 'Quantity', InputControlType::INTEGER, removeWhenEmpty: true),
                    ],
                    blank: ['item' => ''],
                    heading: 'Reward Items',
                    scalarKey: 'item',
                    removeWhenEmpty: true,
                ),
            ],
            identityFollowsLabel: true,
        );
    }

    /**
     * Income schedules -- the `schedules` list of `assets/Data/income.php`,
     * the file the Engine's IncomeCatalog reads. A project without the file
     * has no income; the first saved schedule creates it.
     *
     * A schedule's id follows its name until a script names it, so payday,
     * collect_income and adjust_income keep resolving. Its pay table is an
     * ordered list of condition rows; the first that holds sets the pay.
     *
     * @return RecordSchema
     */
    private static function incomeSchedules(): RecordSchema
    {
        $fields = [
            new RecordField('id', 'Id', isReadOnly: true),
            new RecordField('name', 'Name'),
            new RecordField('conditions', 'Runs When', removeWhenEmpty: true, codec: RecordFieldCodec::CONDITIONS),
            new RecordField('cadence', 'Counts', options: IncomeCadence::values()),
            // Seconds of active play, steps or won battles, by cadence.
            'interval' => new RecordField('interval', 'Pays Every', InputControlType::INTEGER, removeWhenEmpty: true),
            'idleTimeout' => new RecordField(
                'idleTimeout',
                'Idle After (s)',
                InputControlType::INTEGER,
                removeWhenEmpty: true,
                displayDefault: strval(IncomeSchedule::DEFAULT_IDLE_TIMEOUT),
            ),
            new RecordField('amount', 'Pay', InputControlType::INTEGER),
            new RecordField(
                'delivery',
                'Delivery',
                options: IncomeDelivery::values(),
                removeWhenEmpty: true,
                displayDefault: IncomeDelivery::DEPOSIT->value,
            ),
        ];

        return new RecordSchema(
            key: 'income_schedules',
            entryNoun: 'income schedule',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/' . IncomeCatalog::FILE,
            fields: array_values($fields),
            // Only an active-time schedule has an idle timeout, and the event
            // cadence has no interval: changing the cadence drops what no longer applies.
            fieldsFor: static function (array $row) use ($fields): array {
                $cadence = IncomeCadence::tryFrom(strval($row['cadence'] ?? '')) ?? IncomeCadence::ACTIVE_TIME;
                $shaped = $fields;
                if (! $cadence->isCounted()) { unset($shaped['interval']); }
                if ($cadence !== IncomeCadence::ACTIVE_TIME) { unset($shaped['idleTimeout']); }
                return array_values($shaped);
            },
            labelKey: 'name',
            identityKey: 'id',
            blank: [
                'id' => 'new-income',
                'name' => 'New Income',
                'cadence' => IncomeCadence::ACTIVE_TIME->value,
                'interval' => 3600,
                'amount' => 0,
            ],
            projection: new KeyedListProjection('schedules'),
            subList: new RecordSubList(
                key: 'rates',
                prefix: 'rate',
                singular: 'rate',
                fields: [
                    // Required at runtime: a row without conditions would always hold.
                    new RecordField('conditions', 'When', codec: RecordFieldCodec::CONDITIONS),
                    new RecordField('amount', 'Pay', InputControlType::INTEGER),
                ],
                blank: ['conditions' => [], 'amount' => 0],
                heading: 'Pay Rates',
                removeWhenEmpty: true,
            ),
            identityFollowsLabel: true,
        );
    }

    /**
     * Quest waymarks: where an objective sends the player, or, for a quest's
     * start waymarks, where it starts. Each names a map and at most one
     * stable subject on it, chosen from that map's own events, NPCs, world
     * objects or landmarks, never coordinates. Its conditions say when it
     * shows: a phase, or one part of free-order work.
     */
    private static function questWaymarks(string $key, string $prefix, string $singular, string $heading): RecordSubList
    {
        $subjects = array_map(static fn(QuestWaymarkSubject $subject): string => $subject->value, QuestWaymarkSubject::cases());

        return new RecordSubList(
            key: $key,
            prefix: $prefix,
            singular: $singular,
            fields: [
                RecordField::reference('map', 'Map', 'maps'),
                RecordField::mapReference(QuestWaymarkSubject::EVENT->value, 'Event', 'event_markers', 'map'),
                RecordField::mapReference(QuestWaymarkSubject::NPC->value, 'NPC', 'map_npcs', 'map'),
                RecordField::mapReference(QuestWaymarkSubject::OBJECT->value, 'Object', 'map_world_objects', 'map'),
                RecordField::mapReference(QuestWaymarkSubject::LANDMARK->value, 'Landmark', 'map_landmarks', 'map'),
                new RecordField('conditions', 'Shows When', removeWhenEmpty: true, codec: RecordFieldCodec::CONDITIONS),
            ],
            blank: ['map' => ''],
            exclusiveFields: [$subjects],
            heading: $heading,
            removeWhenEmpty: true,
        );
    }

    /**
     * Classes — `assets/Data/classes.php`, the plain data the engine's
     * `ClassStore` reads: growth curves, equipment types, skills learned by
     * level, and the curriculum of Mastery nodes the role recommends. A class
     * is addressed by its numeric id; new ones take the next.
     *
     * @return RecordSchema
     */
    private static function classes(): RecordSchema
    {
        $curves = [];

        foreach (self::CLASS_CURVE_STATS as $stat => $label) {
            $curves[] = new RecordField("parameterCurves.{$stat}.baseValue", "{$label} Base", InputControlType::INTEGER);
            $curves[] = new RecordField("parameterCurves.{$stat}.extraGrowth", "{$label} Growth", InputControlType::INTEGER);
            $curves[] = new RecordField("parameterCurves.{$stat}.flatIncrement", "{$label} Per Level", InputControlType::INTEGER);
        }

        return new RecordSchema(
            key: 'classes',
            entryNoun: 'class',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/Data/classes.php',
            fields: [
                new RecordField('id', 'Id', InputControlType::INTEGER, isReadOnly: true),
                new RecordField('name', 'Name', uniqueAcrossRecords: true),
                new RecordField('description', 'Description'),
                new RecordField('note', 'Note'),
                new RecordField('initialLevel', 'Initial Level', InputControlType::INTEGER),
                new RecordField('maxLevel', 'Max Level', InputControlType::INTEGER),
                new RecordField('equipment.weapons', 'Weapon Types', codec: RecordFieldCodec::CSV_LIST, reference: 'weapon_types'),
                new RecordField('equipment.armor', 'Armor Types', codec: RecordFieldCodec::CSV_LIST, reference: 'armor_types'),
                // The Mastery nodes the role recommends, by node id; a guide, never a limit.
                new RecordField('curriculum', 'Curriculum', codec: RecordFieldCodec::CSV_LIST, removeWhenEmpty: true),
                new RecordField('experienceCurve.baseValue', 'EXP Base', InputControlType::INTEGER),
                new RecordField('experienceCurve.extraValue', 'EXP Extra', InputControlType::INTEGER),
                new RecordField('experienceCurve.accelerationA', 'EXP Accel A', InputControlType::INTEGER),
                new RecordField('experienceCurve.accelerationB', 'EXP Accel B', InputControlType::INTEGER),
                ...$curves,
            ],
            labelKey: 'name',
            identityKey: 'id',
            blank: [
                'id' => 1,
                'name' => 'New Class',
                'description' => '',
                'initialLevel' => 1,
                'maxLevel' => 99,
                'equipment' => ['weapons' => [], 'armor' => []],
                'skillsToLearn' => [],
                'experienceCurve' => ['baseValue' => 30, 'extraValue' => 20, 'accelerationA' => 30, 'accelerationB' => 30],
                'parameterCurves' => [
                    'totalHp' => ['baseValue' => 120, 'extraGrowth' => 500, 'flatIncrement' => 40],
                    'totalMp' => ['baseValue' => 12, 'extraGrowth' => 100, 'flatIncrement' => 10],
                    'attack' => ['baseValue' => 10, 'extraGrowth' => 50, 'flatIncrement' => 1],
                    'defence' => ['baseValue' => 10, 'extraGrowth' => 30, 'flatIncrement' => 1],
                    'magicAttack' => ['baseValue' => 10, 'extraGrowth' => 50, 'flatIncrement' => 1],
                    'magicDefence' => ['baseValue' => 10, 'extraGrowth' => 30, 'flatIncrement' => 1],
                    'speed' => ['baseValue' => 10, 'extraGrowth' => 20, 'flatIncrement' => 1],
                    'grace' => ['baseValue' => 10, 'extraGrowth' => 15, 'flatIncrement' => 1],
                    'evasion' => ['baseValue' => 5, 'extraGrowth' => 10, 'flatIncrement' => 1],
                ],
            ],
            subList: new RecordSubList(
                key: 'skillsToLearn',
                prefix: 'learn',
                singular: 'skill to learn',
                fields: [
                    new RecordField('level', 'Level', InputControlType::INTEGER),
                    RecordField::reference('skill', 'Skill', 'skills'),
                    new RecordField('note', 'Note', removeWhenEmpty: true),
                ],
                blank: ['level' => 2, 'skill' => ''],
            ),
        );
    }

    /**
     * Enemies — one record per file under `assets/Data/Enemies`, the form the
     * engine's `EnemyRecord` reads. Each file returns
     * `['class' => Enemy::class, 'data' => [...]]`; `enemies.php` is the
     * barrel that loads them.
     *
     * Action patterns name skills in the project's skill catalogue, so a
     * pattern is edited by picking the skill rather than rebuilding it.
     *
     * @return RecordSchema
     */
    private static function enemies(): RecordSchema
    {
        return new RecordSchema(
            key: 'enemies',
            entryNoun: 'enemy',
            storage: RecordStorage::DIRECTORY,
            relativePath: 'assets/Data/' . EnemyCatalog::DIRECTORY,
            fields: [
                new RecordField('name', 'Name', uniqueAcrossRecords: true),
                new RecordField('level', 'Level', InputControlType::INTEGER),
                RecordField::reference('imagePath', 'Sprite', 'enemy_sprites'),
                new RecordField('stats.maxHp', 'Max HP', InputControlType::INTEGER),
                new RecordField('stats.maxMp', 'Max MP', InputControlType::INTEGER),
                new RecordField('stats.attack', 'Attack', InputControlType::INTEGER),
                new RecordField('stats.defence', 'Defence', InputControlType::INTEGER),
                new RecordField('stats.magicAttack', 'Magic Attack', InputControlType::INTEGER),
                new RecordField('stats.magicDefence', 'Magic Defence', InputControlType::INTEGER),
                new RecordField('stats.speed', 'Speed', InputControlType::INTEGER),
                new RecordField('stats.grace', 'Grace', InputControlType::INTEGER),
                new RecordField('stats.evasion', 'Evasion', InputControlType::INTEGER),
                new RecordField('rewards.experience', 'Reward EXP', InputControlType::INTEGER),
                // Mastery points (SP) every travelling member earns with the EXP; an enemy without them gives none.
                new RecordField('rewards.skillPoints', 'Reward SP', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('rewards.gold', 'Reward Gold', InputControlType::INTEGER),
                new RecordField('elementAffinities', 'Element Affinities', removeWhenEmpty: true, codec: RecordFieldCodec::AFFINITIES),
                new RecordField('stateResistances', 'State Resistances', removeWhenEmpty: true, codec: RecordFieldCodec::KEY_VALUES),
                RecordField::reference('knowledgeSubjectId', 'Knowledge Subject', 'knowledge_subjects', allowsNone: true),
                // Where it lives, so a graphical battle stands it on its arena's land or water, or in the air over either.
                new RecordField('habitat', 'Habitat', options: array_column(EnemyHabitat::cases(), 'value'), removeWhenEmpty: true,
                    displayDefault: EnemyHabitat::LAND->value),
                self::counterAttackField(),
                // What the enemy attacks with when none of its patterns
                // applies: a battle-usable basic skill, or the Engine's own
                // attack, the same choice an actor makes.
                new RecordField('attackSkill', 'Attack Skill', reference: 'attack_skills', removeWhenEmpty: true,
                    allowsNone: true, displayDefault: ActorAuthoring::BUILT_IN_ATTACK),
            ],
            labelKey: 'name',
            identityKey: 'name',
            subList: new RecordSubList(
                key: 'actionPatterns',
                prefix: 'pattern',
                singular: 'action pattern',
                fields: [
                    RecordField::reference('skill', 'Skill', 'skills'),
                    new RecordField('rating', 'Rating', InputControlType::INTEGER),
                    new RecordField(
                        'condition.type',
                        'Condition',
                        options: array_map(static fn(ActionConditionType $type): string => $type->value, ActionConditionType::cases()),
                        removeWhenEmpty: true,
                        displayDefault: ActionConditionType::ALWAYS->value,
                    ),
                    new RecordField('condition.range', 'Range (min, max)', removeWhenEmpty: true, codec: RecordFieldCodec::POINT),
                    new RecordField('condition.a', 'Condition A', InputControlType::INTEGER, removeWhenEmpty: true),
                    new RecordField('condition.b', 'Condition B', InputControlType::INTEGER, removeWhenEmpty: true),
                ],
                blank: ['skill' => '', 'rating' => 5],
            ),
            subLists: [
                // What the enemy may drop when defeated, each with its chance
                // (0 to 1). The Engine resolves the item by its definition id.
                new RecordSubList(
                    key: 'rewards.items',
                    prefix: 'drop',
                    singular: 'drop',
                    fields: [
                        RecordField::reference('item', 'Item', 'inventory'),
                        new RecordField('rate', 'Drop Rate', InputControlType::FLOAT),
                    ],
                    blank: ['item' => '', 'rate' => 0.1],
                    heading: 'Drops',
                    removeWhenEmpty: true,
                ),
            ],
            // A new enemy needs a real sprite to load, so it starts on the
            // project's first one; a project with no enemy sprites cannot
            // author an enemy yet, and creation refuses, saying so, rather
            // than writing a record the engine would reject.
            makeBlank: static function (string $name, string $projectRoot): array {
                $spriteDirectory = rtrim($projectRoot, DIRECTORY_SEPARATOR) . '/assets/Graphics/Enemies';
                $sprites = is_dir($spriteDirectory)
                    ? array_values(array_filter(
                        (array) scandir($spriteDirectory),
                        static fn(mixed $entry): bool => is_string($entry)
                            && ! str_starts_with($entry, '.')
                            && is_file($spriteDirectory . '/' . $entry),
                    ))
                    : [];

                if ($sprites === []) {
                    throw new RecordRefusal('A new enemy starts on the project\'s first enemy sprite. Add one under assets/Graphics/Enemies first.');
                }

                return [
                    'name' => $name,
                    'level' => 1,
                    // graphics() appends the extension itself, so the stem is
                    // what an imagePath stores.
                    'imagePath' => pathinfo($sprites[0], PATHINFO_FILENAME),
                    'stats' => [
                        'maxHp' => 10, 'maxMp' => 10, 'attack' => 5, 'defence' => 5, 'magicAttack' => 5,
                        'magicDefence' => 5, 'speed' => 5, 'grace' => 1, 'evasion' => 0,
                    ],
                    'rewards' => ['experience' => 1, 'gold' => 1],
                ];
            },
            recordClass: Enemy::class,
        );
    }

    /**
     * Skills: one record per file under `assets/Data/Skills`, in the form
     * the Engine's SkillRecord reads, numbered in the order menus list them.
     * A skill's kind (an attack, an ability or a spell) is a value of the
     * record; a spell also states its effect type. Effects are a list, each
     * a `type` with that type's own values. `skills.php` is the barrel that
     * returns them.
     *
     * @return RecordSchema
     */
    private static function skills(): RecordSchema
    {
        $fields = [
            new RecordField('kind', 'Kind', options: array_keys(SkillRecord::KINDS)),
            new RecordField('name', 'Name', uniqueAcrossRecords: true),
            new RecordField('description', 'Description'),
            new RecordField('icon', 'Icon'),
            new RecordField('cost', 'Cost', InputControlType::INTEGER),
            new RecordField('cooldown', 'Cooldown', InputControlType::INTEGER),
            new RecordField('occasion', 'Occasion', options: array_map(static fn(Occasion $occasion): string => $occasion->value, Occasion::cases())),
            new RecordField('scope.side', 'Scope Side', options: array_map(static fn(ItemScopeSide $side): string => $side->value, ItemScopeSide::cases())),
            new RecordField('scope.number', 'Scope Number', options: array_map(static fn(ItemScopeNumber $number): string => $number->value, ItemScopeNumber::cases())),
            new RecordField('scope.status', 'Scope Status', options: array_map(static fn(ItemScopeStatus $status): string => $status->value, ItemScopeStatus::cases())),
            new RecordField('scope.targetCount', 'Target Count', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: 'Auto'),
            new RecordField('battleTargeting.shape', 'Battle Targets', options: array_map(
                static fn(\Ichiloto\Engine\Battle\Formation\BattleTargetShape $shape): string => $shape->value,
                \Ichiloto\Engine\Battle\Formation\BattleTargetShape::cases()), removeWhenEmpty: true, displayDefault: 'scope'),
            new RecordField('battleTargeting.ignoreCover', 'Ignore Cover', InputControlType::BOOLEAN, removeWhenEmpty: true, displayDefault: 'false'),
            new RecordField('invocation.message', 'Battle Message', displayDefault: self::SKILL_MESSAGE_DEFAULT),
            new RecordField('invocation.speed', 'Invoke Speed', InputControlType::INTEGER),
            new RecordField('invocation.accuracy', 'Accuracy', InputControlType::INTEGER),
            new RecordField('invocation.repeat', 'Repeat', InputControlType::INTEGER),
            new RecordField('invocation.apGain', 'AP Gain', InputControlType::INTEGER),
            new RecordField('invocation.hitScope', 'Hit Roll', reference: 'resolution_scopes', removeWhenEmpty: true, allowsNone: true, displayDefault: SkillResolutionScope::PER_HIT->value),
            new RecordField('invocation.criticalScope', 'Critical Roll', reference: 'resolution_scopes', removeWhenEmpty: true, allowsNone: true, displayDefault: SkillResolutionScope::PER_HIT->value),
            new RecordField(
                'animationId',
                'Animation',
                InputControlType::INTEGER,
                reference: 'animation_ids',
                removeWhenEmpty: true,
                allowsNone: true,
                displayDefault: '(Automatic)',
            ),
            // How large the bound animation's target effect plays: one timeline serves every grade of a spell.
            self::animationScaleField(),
            // The values still awaiting the author (cost, occasion, scope, effects, effects.0.formula, effects.0.variance), left out of the record
            // until assigned: the Engine keeps such a record as a draft nobody can learn or cast, and never guesses them.
            new RecordField(SkillDraft::KEY, 'Awaiting Author', codec: RecordFieldCodec::CSV_LIST, removeWhenEmpty: true, displayDefault: '(none)'),
        ];
        // Only a spell has an effect type; left out, the Engine infers it
        // from the spell's effects.
        $effectType = new RecordField('effectType', 'Effect Type', reference: 'magic_effect_types', removeWhenEmpty: true, allowsNone: true, displayDefault: '(from its effects)');
        $formula = static fn(bool $resolves): array => [
            new RecordField('formula', 'Formula'),
            new RecordField('element', 'Element', reference: 'elements', removeWhenEmpty: true, allowsNone: true, displayDefault: '(none)'),
            new RecordField('variance', 'Variance', InputControlType::FLOAT),
            new RecordField('isCriticalHit', 'Can Critical', InputControlType::BOOLEAN, removeWhenEmpty: true),
            ...($resolves ? [new RecordField('resolutionKind', 'Resolves As', reference: 'resolution_kinds', removeWhenEmpty: true, allowsNone: true, displayDefault: '(by effect)'),
                new RecordField('ignoresProtection', 'Ignore Guard / Protection', InputControlType::BOOLEAN, removeWhenEmpty: true, displayDefault: 'false')] : []),
        ];
        $variants = [];

        foreach (array_keys(SkillRecord::FORMULA_EFFECTS) as $type) {
            $variants[$type] = $formula($type === 'hp_damage');
        }

        $variants['add_state'] = [
            RecordField::reference('stateId', 'State', 'states'),
            new RecordField('chancePercent', 'Chance %', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '100'),
            new RecordField('guaranteed', 'Guaranteed', InputControlType::BOOLEAN, removeWhenEmpty: true, displayDefault: 'false'),
            // When the state is rolled: always, or only on a surviving target the action's earlier damage hit.
            new RecordField('trigger', 'Applies', options: array_map(static fn(SkillSecondaryTrigger $trigger): string => $trigger->value,
                SkillSecondaryTrigger::cases()), removeWhenEmpty: true, displayDefault: SkillSecondaryTrigger::ALWAYS->value),
            // Battle only: the bearer's turns the state stays pending before it takes effect for its whole duration.
            new RecordField('delayTurns', 'Pending Turns', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '0 (at once)'),
        ];
        $variants['prepare_counter'] = [
            RecordField::reference('skill', 'Response Skill', 'counter_skills'),
            RecordField::reference('stateId', 'Stance State', 'states'),
        ];
        // Battle only and the warning's sole effect: the follow-up it schedules, picked from the skills the Engine
        // resolves as one, and how many turns each living opponent gets to respond before it lands.
        $variants['prepare_response_window'] = [
            RecordField::reference('skill', 'Follow-up Skill', ReferenceCatalog::RESPONSE_SKILLS),
            new RecordField('responseTurns', 'Response Turns', InputControlType::INTEGER),
        ];
        $variants['reset_atb'] = [];
        $variants['change_formation'] = [new RecordField('operation', 'Formation Change', options: array_map(
            static fn(\Ichiloto\Engine\Battle\Formation\BattleFormationChange $operation): string => $operation->value,
            \Ichiloto\Engine\Battle\Formation\BattleFormationChange::cases()))];
        $variants['remove_state'] = [
            new RecordField('stateIds', 'States', reference: 'states', codec: RecordFieldCodec::CSV_LIST),
            // Rolled for each listed state the target has (a 75% treatment cures three times in four).
            new RecordField('chancePercent', 'Chance %', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '100'),
        ];
        // What a reveal uncovers about each target for the rest of the battle, and the chance it succeeds.
        $variants['reveal'] = [
            new RecordField('facts', 'Reveals', reference: 'reveal_facts', codec: RecordFieldCodec::CSV_LIST),
            new RecordField('chancePercent', 'Chance %', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '100'),
        ];
        $variants['modify_stat_stage'] = [
            new RecordField('stat', 'Stat', options: Character::buffableStats()),
            new RecordField('delta', 'Stages', InputControlType::INTEGER),
            new RecordField('affectsUser', 'On User', InputControlType::BOOLEAN, removeWhenEmpty: true),
        ];

        return new RecordSchema(
            key: 'skills',
            entryNoun: 'skill',
            prepareEdit: static function (array $entry, string $field): array {
                if ($field === 'battleTargeting.shape') {
                    $shape = \Ichiloto\Engine\Battle\Formation\BattleTargetShape::tryFrom($entry['battleTargeting']['shape'] ?? 'scope');
                    if ($shape === \Ichiloto\Engine\Battle\Formation\BattleTargetShape::LINE) {
                        $entry['scope']['number'] = ItemScopeNumber::ONE->value;
                    } elseif (in_array($shape, [\Ichiloto\Engine\Battle\Formation\BattleTargetShape::FRONT_ROW, \Ichiloto\Engine\Battle\Formation\BattleTargetShape::BACK_ROW], true)) {
                        $entry['scope']['number'] = ItemScopeNumber::ALL->value;
                    }
                }
                return $entry;
            },
            storage: RecordStorage::DIRECTORY,
            relativePath: 'assets/Data/' . SkillCatalog::DIRECTORY,
            fields: $fields,
            labelKey: 'name',
            identityKey: 'name',
            blank: [
                'kind' => 'special',
                'name' => 'New Skill',
                'description' => '',
                'icon' => '',
                'cost' => 0,
                'cooldown' => 0,
                'occasion' => Occasion::BATTLE_SCREEN->value,
                'scope' => ['side' => ItemScopeSide::ENEMY->value, 'number' => ItemScopeNumber::ONE->value, 'status' => ItemScopeStatus::ALIVE->value],
                'invocation' => ['message' => self::SKILL_MESSAGE_DEFAULT, 'speed' => 0, 'accuracy' => 100, 'repeat' => 1, 'apGain' => 10],
                'effects' => [],
            ],
            subList: new RecordSubList(
                key: 'effects',
                prefix: 'effect',
                singular: 'effect',
                fields: [
                    new RecordField('type', 'Type', options: SkillRecord::getEffectTypes()),
                ],
                blank: ['type' => 'hp_damage', 'formula' => '$user->stats->attack * 2', 'variance' => 0.2],
                variants: $variants,
                variantKey: 'type',
            ),
            // A spell has an effect type; a learned non-magic ability may grant a counter attack instead.
            fieldsFor: static fn(array $row): array => strval($row['kind'] ?? '') === 'magic' ? [...$fields, $effectType] : [...$fields, self::counterAttackField()],
            recordClass: Skill::class,
            numberedFiles: true,
            saveCheck: static function (array $payload, string $root): ?string {
                try {
                    $data = $payload['data'] ?? [];
                    SkillDraft::isDraft($data) ? SkillDraft::fromArray($data) : SkillRecord::readSkill($data);
                    return null;
                } catch (\Throwable $failure) {
                    return $failure->getMessage();
                }
            },
        );
    }

    /**
     * Skits — one file per skit under `assets/Data/Skits`, scanned by the
     * engine's `SkitManager`. Fully editable, beats included.
     *
     * The engine keys skits by their payload `id`, never by filename, so
     * editing an id does not require renaming the file.
     *
     * @return RecordSchema
     */
    private static function skits(): RecordSchema
    {
        return new RecordSchema(
            key: 'skits',
            entryNoun: 'skit',
            storage: RecordStorage::DIRECTORY,
            relativePath: 'assets/Data/Skits',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('title', 'Title'),
                new RecordField('where', 'Where', codec: RecordFieldCodec::CSV_LIST, reference: 'maps',
                    removeWhenEmpty: true),
                // Only for a skit whose content needs one setting wherever it plays; otherwise the place's shows.
                new RecordField(\Ichiloto\Engine\Field\SkitBackdrop::SKIT_KEY, 'Backdrop', reference: 'png_assets', removeWhenEmpty: true,
                    allowsNone: true, displayDefault: self::SKIT_BACKDROP_NONE),
                new RecordField('conditions', 'Conditions', removeWhenEmpty: true, codec: RecordFieldCodec::CONDITIONS),
                new RecordField('speed', 'Speed (chars/sec)', InputControlType::INTEGER, removeWhenEmpty: true),
                // How it plays (offered at the field prompt, or selected by a story script) and its lifecycle sounds.
                ...SkitPlaybackFields::getSkitFields(),
            ],
            labelKey: 'title',
            identityKey: 'id',
            blank: [
                'id' => 'new-skit',
                'title' => 'New Skit',
                'beats' => [
                    ['actor' => '', 'text' => 'Say something.'],
                ],
            ],
            subList: new RecordSubList(
                key: 'beats',
                prefix: 'beat',
                singular: 'beat',
                fields: [
                    RecordField::reference('actor', 'Actor', 'actor_ids', allowsNone: true, noneLabel: '(Non-actor speaker)'),
                    new RecordField('speaker', 'Non-actor Speaker', removeWhenEmpty: true),
                    RecordField::emotion(DialogueLineSpeaker::forSkitBeat()),
                    new RecordField('text', 'Text'),
                ],
                blank: ['actor' => '', 'text' => 'Say something.'],
                exclusiveFields: [['actor', 'speaker']],
            ),
            // The Engine skips a Skit whose trigger or sounds it cannot read, so neither is written.
            saveCheck: static fn(array $payload): ?string => SkitPlaybackFields::checkSkit($payload),
        );
    }

    /**
     * Event scripts — one command list per file under `assets/Events`, run by
     * the engine's `EventInterpreter` when a `ScriptEventTrigger` fires.
     *
     * Each file returns a bare list, so `listPayloadKey` wraps it into the
     * record model. Command fields vary by `type`, which is what
     * `RecordSubList::$variants` exists for.
     *
     * @return RecordSchema
     */
    private static function commonEvents(bool $graphical, ?ScriptCommandCatalog $commands): RecordSchema
    {
        return new RecordSchema(
            key: 'common_events',
            entryNoun: 'event script',
            storage: RecordStorage::DIRECTORY,
            relativePath: 'assets/Events',
            fields: [
                new RecordField('__scriptId', 'Script Id', isReadOnly: true),
            ],
            labelKey: '__scriptId',
            identityKey: null,
            blank: [
                'commands' => [
                    ['type' => 'text', 'name' => '', 'text' => 'Something happens.'],
                ],
            ],
            // A reusable script is what cinematic sessions call, so it is edited with their full vocabulary.
            subList: CutsceneSchemas::cinematicCommandList('commands', $graphical,
                ['type' => 'text', 'name' => '', 'text' => 'Something happens.'], commands: $commands),
            listPayloadKey: 'commands',
        );
    }

    /**
     * Configuration — the settings in the project's `config.php` that are not
     * UI vocabulary: saving, accessibility, interface, the field (Always
     * Dash's first value), graphics, audio and the inn. One row per setting, typed by what it holds (a switch, a
     * number, a choice of the enum it is authored as). A setting the engine
     * reads with a default is offered even where the file leaves it out.
     * ProjectConfig owns the file and the rules a value must meet, such as
     * the field zoom's range; Terms shares the same owner.
     *
     * @return RecordSchema
     */
    private static function configuration(bool $graphical = false): RecordSchema
    {
        return new RecordSchema(
            key: 'configuration',
            entryNoun: 'setting',
            storage: RecordStorage::CONFIG_SUBTREE,
            relativePath: 'config.php',
            fields: [
                new RecordField('path', 'Setting', isReadOnly: true),
                new RecordField('value', 'Value'),
            ],
            labelKey: 'path',
            identityKey: 'path',
            configPath: ['save', 'accessibility', 'ui', 'field', 'graphics', 'audio', 'inn'],
            // Battle condition effects have Terminal and graphical variants, so both editors bind them.
            subLists: [...($graphical ? InnPresentationFields::getBindingLists('value') : []),
                ...array_map(static fn(BattleConditionGroup $group): RecordSubList => $group->getBindingList('value'), BattleConditionGroup::cases())],
            subListsFor: static fn(array $row): array => match (true) {
                ($row['path'] ?? null) === ProjectConfig::INN_PRESENTATION
                    => ($list = InnPresentationFields::getBindingList($row['value'] ?? null, 'value')) !== null ? [$list->prefix] : [],
                ($group = BattleConditionGroup::findByConfigPath(strval($row['path'] ?? ''))) !== null => [$group->getBindingList('value')->prefix],
                default => [],
            },
            fieldsFor: static function (array $row) use ($graphical): array {
                if (($row['path'] ?? null) === ProjectConfig::INN_PRESENTATION) {
                    return [new RecordField('path', 'Setting', isReadOnly: true),
                        ...InnPresentationFields::getFields($row['value'] ?? null, 'value', 'Rest Presentation', $graphical)];
                }
                // Each binding is chosen in its own rows: a state or stat and the effect it plays.
                if (BattleConditionGroup::findByConfigPath(strval($row['path'] ?? '')) !== null) {
                    return [new RecordField('path', 'Setting', isReadOnly: true)];
                }
                // A setting the engine knows is the type of its default, so an
                // authored value of another type is repaired on edit.
                $value = array_key_exists('default', $row) ? $row['default'] : ($row['value'] ?? null);
                $default = array_key_exists('default', $row) ? ProjectRecord::stringify($row['default']) : null;

                $reference = ProjectConfig::getEngineReference(strval($row['path'] ?? ''));

                return [
                    new RecordField('path', 'Setting', isReadOnly: true),
                    match (true) {
                        // A setting naming another resource is chosen, never spelled.
                        $reference !== null => RecordField::reference('value', 'Value', $reference, allowsNone: true, noneLabel: 'None'),
                        // An enum setting is a choice of its cases by name: some
                        // enums' values (a colour's terminal code) are not text
                        // an author can read.
                        $value instanceof \UnitEnum => new RecordField(
                            'value',
                            'Value',
                            options: array_map(static fn(\UnitEnum $case): string => $case->name, $value::cases()),
                            enumClass: $value::class,
                        ),
                        is_bool($value) => RecordField::boolean('value', 'Value', removeWhenEmpty: false, displayDefault: $default),
                        is_int($value) => new RecordField('value', 'Value', InputControlType::INTEGER, displayDefault: $default),
                        is_float($value) => new RecordField('value', 'Value', InputControlType::FLOAT, displayDefault: $default),
                        default => new RecordField('value', 'Value', displayDefault: $default),
                    },
                ];
            },
        );
    }

    /**
     * UI vocabulary — the `vocab` and `messages` trees of the project's
     * `config.php`, flattened to one editable row per term.
     *
     * ProjectConfig shares these records with Configuration's settings and
     * patches literal leaves only. Unrelated comments and expressions stay
     * untouched; opaque term values are individually read-only.
     *
     * @return RecordSchema
     */
    private static function terms(): RecordSchema
    {
        return new RecordSchema(
            key: 'terms',
            entryNoun: 'term',
            storage: RecordStorage::CONFIG_SUBTREE,
            relativePath: 'config.php',
            fields: [
                new RecordField('path', 'Term', isReadOnly: true),
                new RecordField('value', 'Value'),
            ],
            labelKey: 'path',
            identityKey: 'path',
            configPath: ['vocab', 'messages'],
            // A message the Engine says reads as its default until the project rewords it.
            fieldsFor: static fn(array $row): array => [
                new RecordField('path', 'Term', isReadOnly: true),
                new RecordField('value', 'Value', displayDefault: array_key_exists('default', $row) ? ProjectRecord::stringify($row['default']) : null),
            ],
        );
    }

    /**
     * Types: the project's elements, the `elements` list of
     * `assets/Data/system.php` that the Engine's element registry reads (its
     * own defaults when the list is empty). Weapon, armor and equipment
     * types are the Engine's own enums, not project data, and nothing reads
     * `assets/Data/Types`. The category shares `system.php` with System,
     * each saving only what it changed.
     *
     * @return RecordSchema
     */
    private static function types(): RecordSchema
    {
        return new RecordSchema(
            key: 'types',
            entryNoun: 'type table',
            storage: RecordStorage::LIST_FILE,
            relativePath: 'assets/Data/system.php',
            fields: [],
            labelKey: 'title',
            identityKey: null,
            projection: new WholeFileProjection(['elements']),
            subLists: [
                // An element is one name, as the file authors it. A list the
                // game would refuse (a name twice, an empty one) is reported
                // by validation; an empty list means the Engine's defaults.
                new RecordSubList(
                    key: 'elements',
                    prefix: 'element',
                    singular: 'element',
                    fields: [new RecordField('name', 'Element')],
                    blank: ['name' => 'New Element'],
                    heading: 'Elements',
                    scalarKey: 'name',
                    removeWhenEmpty: true,
                ),
            ],
            labelFor: static fn(array $payload): string => 'Elements',
        );
    }

    /**
     * Tilesets: one file per tileset under `assets/Data/Tilesets`, in the
     * form the Engine's Tileset reads. A map names its tileset by the file's
     * name, so the file keeps its name when the tileset is renamed. A
     * tileset names its RPG Maker sheets, the tiles drawn above characters
     * or as tables, the shadow its raised tiles cast, the tile that marks
     * missing art, the pieces maps are built from, keyed by piece id:
     * a stamped piece's glyph rows with its tile rows on each tile layer, or
     * a connected piece's glyph and tile for each shape of a line, and the
     * terrain kinds world maps are painted in ({@see terrainKindList()}) and
     * the tile layers whose tiles stack ({@see tilesetStackList()}). The
     * graphical editor also edits what tiles show at ground level, which
     * validation alone reads, and the thickets characters walk through hidden
     * in the graphical field ({@see tilesetThicketList()}).
     *
     * @return RecordSchema
     */
    private static function tilesets(bool $graphical = false): RecordSchema
    {
        $layer = new RecordField('layer', 'Tile Layer');
        $tilesFor = static fn(?string $valueField, RecordField $value, array $blank): RecordSubList => new RecordSubList(
            key: 'tiles',
            prefix: 'tiles',
            singular: 'tile layer',
            fields: [$layer, $value],
            blank: $blank,
            keyField: 'layer',
            valueField: $valueField,
        );

        return new RecordSchema(
            key: 'tilesets',
            entryNoun: 'tileset',
            storage: RecordStorage::DIRECTORY,
            relativePath: 'assets/' . Tileset::DIRECTORY,
            fields: [
                new RecordField('name', 'Name'),
                ...array_map(
                    static fn(TilesetSheet $sheet): RecordField => new RecordField(
                        'sheets.' . $sheet->value,
                        'Sheet ' . $sheet->value,
                        reference: 'png_assets',
                        removeWhenEmpty: true,
                        allowsNone: true,
                        displayDefault: '(none)',
                    ),
                    TilesetSheet::cases(),
                ),
                new RecordField('missingArt', 'Missing Art Tile', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '(none)'),
                new RecordField('above', 'Above Characters', codec: RecordFieldCodec::CSV_INTEGERS, removeWhenEmpty: true),
                new RecordField('tables', 'Tables', codec: RecordFieldCodec::CSV_INTEGERS, removeWhenEmpty: true),
                // A shadow is all three or none; validation names what is missing.
                new RecordField('shadows.casters', 'Shadow Casters', codec: RecordFieldCodec::CSV_TOKENS, removeWhenEmpty: true),
                new RecordField('shadows.width', 'Shadow Width', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('shadows.opacity', 'Shadow Opacity', InputControlType::FLOAT, removeWhenEmpty: true),
                // What tiles show at ground level, for validation alone: graphical authoring, so the GUI editor's.
                ...($graphical ? array_map(static fn(TileAppearance $class): RecordField => new RecordField(
                    TilesetAppearance::DATA_KEY . '.' . $class->value,
                    'Appearance: ' . ucfirst($class->value),
                    codec: RecordFieldCodec::CSV_TOKENS,
                    removeWhenEmpty: true,
                ), TileAppearance::cases()) : []),
            ],
            labelKey: 'name',
            identityKey: null,
            blank: ['name' => 'New Tileset', 'sheets' => []],
            subList: new RecordSubList(
                key: 'pieces',
                prefix: 'piece',
                singular: 'piece',
                fields: [
                    new RecordField('id', 'Id'),
                    new RecordField('name', 'Name'),
                    new RecordField('layer', 'Glyph Layer'),
                    ...($graphical ? [new RecordField('occupancy', 'Physical Footprint', codec: RecordFieldCodec::PHYSICAL_FOOTPRINT,
                        removeWhenEmpty: true)] : []),
                    // The tile layers its stamp leaves in place, as a base piece keeps the ground and water drawn over it:
                    // graphical authoring, so the GUI editor's; the Engine refuses a layer the piece itself writes.
                    ...($graphical ? [new RecordField('keeps', 'Keeps Tile Layers', codec: RecordFieldCodec::CSV_TOKENS,
                        removeWhenEmpty: true)] : []),
                    new RecordField(
                        'connects',
                        'Connects',
                        reference: 'piece_connections',
                        removeWhenEmpty: true,
                        allowsNone: true,
                        displayDefault: '(stamped whole)',
                    ),
                ],
                blank: ['id' => 'new-piece', 'name' => 'New piece', 'layer' => 'fixtures', 'glyphs' => ['#']],
                variants: [
                    '' => [
                        new RecordField('glyphs', 'Glyph Rows', InputControlType::MULTILINE, codec: RecordFieldCodec::LINES),
                        new RecordField('effect', 'Effect', reference: 'effects', removeWhenEmpty: true, allowsNone: true, displayDefault: '(none)'),
                        // Where its art paints doors, which each map's entrances must meet: graphical authoring, so the GUI editor's.
                        ...($graphical ? [new RecordField('doorway', 'Painted Doors', codec: RecordFieldCodec::PIECE_DOORWAY,
                            removeWhenEmpty: true, displayDefault: '(none)')] : []),
                        // Its top rows drawn over the wall behind it, as RPG Maker furniture backs onto a wall: graphical authoring too.
                        ...($graphical ? [new RecordField('overhang', 'Overhang Rows', InputControlType::INTEGER,
                            removeWhenEmpty: true, displayDefault: '(none)')] : []),
                    ],
                    TilesetPiece::LINES => [
                        new RecordField('glyphs.horizontal', 'Across Glyph'),
                        new RecordField('glyphs.vertical', 'Down Glyph'),
                        new RecordField('glyphs.corner', 'Corner Glyph'),
                    ],
                ],
                variantKey: 'connects',
                nestedLists: [
                    '' => $tilesFor('rows', new RecordField('rows', 'Tile Rows', InputControlType::MULTILINE, codec: RecordFieldCodec::LINES), ['layer' => 'tiles', 'rows' => ['0']]),
                    TilesetPiece::LINES => $tilesFor('tile', new RecordField('tile', 'Tile', codec: RecordFieldCodec::SHAPE_TILES), ['layer' => 'tiles', 'tile' => '0']),
                ],
                keyField: 'id',
            ),
            subLists: [self::terrainKindList($graphical), self::tilesetStackList(), self::placeIconList(),
                ...($graphical ? [self::tilesetThicketList(), self::layerOffsetList()] : [])],
            // The Engine reads a tileset's layer offsets with every map drawn with it, so one it would refuse is never written.
            saveCheck: static function (array $payload): ?string {
                try {
                    TileLayerOffset::readAll($payload[TileLayerOffset::DATA_KEY] ?? [], 'Layer offsets');
                    return null;
                } catch (\InvalidArgumentException $error) {
                    return $error->getMessage();
                }
            },
        );
    }

    /**
     * A tileset's layer offsets, the Engine's Tileset::$layerOffsets, keyed by
     * tile layer: where the art of that layer draws, across and down in field
     * cells, on every map drawn with the tileset, so the art owns its own
     * placement (a candle drawn a third of a row up onto its table). A map
     * overrides one in its own tile layer settings. Collision, terminal cells
     * and events stay where they are. Graphical authoring, so the GUI
     * editor's.
     */
    private static function layerOffsetList(): RecordSubList
    {
        return new RecordSubList(
            key: TileLayerOffset::DATA_KEY,
            prefix: 'layerOffset',
            singular: 'layer offset',
            fields: [
                new RecordField('layer', 'Tile Layer', options: [''], entryChoices: ReferenceCatalog::TILESET_TILE_LAYERS),
                new RecordField('offset', 'Offset (across, down; field cells)', codec: RecordFieldCodec::LAYER_OFFSET),
            ],
            blank: ['layer' => 'tiles', 'offset' => [0, 0]],
            heading: 'Layer Offsets',
            removeWhenEmpty: true,
            keyField: 'layer',
            valueField: 'offset',
        );
    }

    /**
     * A tileset's place icons, the Engine's Tileset::$placeIcons, keyed by
     * place type: the piece a map drawn with the tileset shows over an
     * entrance into a place of that type, chosen among its pieces stamped
     * whole, so the type a map's Place Type row names decides the icon every
     * entrance into it should show ({@see \Ichiloto\Editor\Validation\PlaceIconCheck}).
     */
    private static function placeIconList(): RecordSubList
    {
        return new RecordSubList(
            key: Tileset::PLACE_ICONS,
            prefix: 'placeIcon',
            singular: 'place icon',
            fields: [
                new RecordField('type', 'Place Type', reference: \Ichiloto\Editor\Field\PlaceTypeFields::CATEGORY),
                RecordField::entryChoice('piece', 'Icon Piece', 'tileset_whole_pieces', '(a piece)'),
            ],
            blank: ['type' => 'new-type', 'piece' => ''],
            heading: 'Place Icons',
            removeWhenEmpty: true,
            keyField: 'type',
            valueField: 'piece',
        );
    }

    /**
     * A tileset's thickets, the Engine's TilesetThicket, keyed by thicket id:
     * foliage a character walks through hidden in the graphical field, like
     * RPG Maker's bush flag per foliage type. Its depth is the field pixels
     * hidden up from a character's feet, its opacity how the hidden part is
     * drawn (0 masks it), whether it rustles around a walker, and the tiles,
     * other than terrain kinds' own autotiles, that are it; a kind names its
     * own ({@see terrainKindList()}). Graphical authoring, so the GUI
     * editor's; the terminal never draws it.
     */
    private static function tilesetThicketList(): RecordSubList
    {
        return new RecordSubList(
            key: TilesetThicket::DATA_KEY,
            prefix: 'thicket',
            singular: 'thicket',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('name', 'Name'),
                new RecordField('depth', 'Depth (field pixels up from the feet)', InputControlType::INTEGER),
                new RecordField('opacity', 'Hidden Part Opacity (0 masks it)', InputControlType::FLOAT),
                new RecordField('rustle', 'Rustles Around a Walker', InputControlType::BOOLEAN, displayDefault: 'true'),
                new RecordField('tiles', 'Tiles', codec: RecordFieldCodec::CSV_INTEGERS, removeWhenEmpty: true,
                    displayDefault: '(only the kinds naming it)'),
            ],
            blank: ['id' => 'new-thicket', 'name' => 'New thicket', 'depth' => 20, 'opacity' => 0.0, 'rustle' => true],
            heading: 'Thickets',
            removeWhenEmpty: true,
            keyField: 'id',
        );
    }

    /**
     * A tileset's stacks, the Engine's TilesetStack, keyed by stack id: the
     * tile layers, bottom to top, whose tiles a stacked piece is laid across
     * in depth order, so overlapping decorations such as mountain peaks draw
     * as the field orders them. A piece stacks by putting its tiles on the
     * stack's first layer.
     */
    private static function tilesetStackList(): RecordSubList
    {
        return new RecordSubList(
            key: 'stacks',
            prefix: 'stack',
            singular: 'stack',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('layers', 'Tile Layers', codec: RecordFieldCodec::CSV_TOKENS),
            ],
            blank: ['id' => 'new-stack', 'layers' => ['stack-1', 'stack-2']],
            heading: 'Stacks',
            removeWhenEmpty: true,
            keyField: 'id',
        );
    }

    /**
     * A tileset's terrain kinds, the Engine's TerrainKind, keyed by kind id:
     * the glyph and colour it paints, its passage on foot, its encounter
     * terrain, its atlas role, the ground kind a feature stands on (chosen
     * among the tileset's own ground kinds), and its autotile, or that its
     * art is still to be drawn. A corner sheet, chosen among the project's
     * PNG assets, draws the kind's edges on the corners between cells, and
     * corner-edged kinds naming one join group share one edge where they meet.
     */
    private static function terrainKindList(bool $graphical = false): RecordSubList
    {
        return new RecordSubList(
            key: 'kinds',
            prefix: 'kind',
            singular: 'terrain kind',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('name', 'Name'),
                new RecordField('layer', 'Glyph Layer'),
                new RecordField('glyph', 'Glyph'),
                new RecordField('passage', 'Passage', options: array_column(TerrainPassage::cases(), 'value')),
                new RecordField('encounters', 'Encounter Terrain', removeWhenEmpty: true, displayDefault: '(no encounters)'),
                new RecordField('atlas', 'Atlas Role', options: MapAtlasTerrain::ROLES),
                RecordField::entryChoice('ground', 'Stands On', 'terrain_grounds', '(a ground kind)'),
                new RecordField('art.' . TerrainKind::AWAITING_ART, 'Awaiting Art', InputControlType::BOOLEAN, removeWhenEmpty: true,
                    displayDefault: 'false'),
                new RecordField('art.layer', 'Art Tile Layer', removeWhenEmpty: true, displayDefault: '(awaiting art)'),
                new RecordField('art.tile', 'Art Autotile', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '(awaiting art)'),
                // Choosing a corner sheet draws the kind's edges on the corners between cells; none keeps them in each cell.
                new RecordField('art.' . TerrainKind::CORNERS, 'Corner Sheet', reference: 'png_assets', removeWhenEmpty: true, allowsNone: true,
                    displayDefault: '(edges in each cell)'),
                // Corner-edged kinds naming one group, such as a river and a lake, meet with no bank between them.
                new RecordField('art.' . TerrainKind::JOINS, 'Joins', removeWhenEmpty: true, displayDefault: '(edges against every kind)'),
                new RecordField('keeps', 'Keeps Tile Layers', codec: RecordFieldCodec::CSV_TOKENS, removeWhenEmpty: true),
                // The thicket its autotile is, chosen among the tileset's thickets: graphical authoring, so the GUI editor's.
                ...($graphical ? [RecordField::entryChoice('thicket', 'Thicket', 'tileset_thickets', '(hides nobody)')] : []),
            ],
            blank: ['id' => 'new-kind', 'name' => 'New kind', 'layer' => 'terrain', 'glyph' => '<fg=green>.</>',
                'art' => [TerrainKind::AWAITING_ART => true], 'passage' => TerrainPassage::WALK->value, 'atlas' => 'ground'],
            heading: 'Terrain Kinds',
            removeWhenEmpty: true,
            keyField: 'id',
        );
    }

    /**
     * A counter attack: the skill a battler responds with when a physical
     * hit lands on it, after the attacker returns, never chaining. It is off
     * unless chosen, and choosing none removes it, as the Engine reads an
     * omitted counterAttack. The picker offers only skills the Engine's
     * CounterAttackRule accepts.
     */
    private static function counterAttackField(): RecordField
    {
        return new RecordField('counterAttack.skill', 'Counter Attack', reference: 'counter_skills', removeWhenEmpty: true,
            allowsNone: true, displayDefault: '(no counter)');
    }

    /** Where battle art is bound to battlers as data, the Engine's {@see BattlerBindings::FILE}. */
    public const string BATTLERS_PATH = 'assets/' . BattlerBindings::FILE;

    /**
     * One side of the battler bindings: which art an actor or enemy fights
     * with in a graphical battle, edited from that actor's or enemy's own
     * page. Each record is one identity (an actor's definition id, an
     * enemy's name, as the battle catalog keys them) with its base artwork,
     * its pose roles and its body profile against the scale reference. Image
     * sizes are the files', never stored. The terminal battle never reads it.
     *
     * @param 'actors'|'enemies' $side
     */
    private static function battlerArt(string $side): RecordSchema
    {
        $actors = $side === 'actors';
        $poseFields = [
            RecordField::reference('image', 'Image', 'png_assets'),
            new RecordField('pivot', 'Ground Point', codec: RecordFieldCodec::NORMALIZED_POINT, removeWhenEmpty: true, displayDefault: '0.5, 1 (bottom centre)'),
            new RecordField('reach', 'Reach (forward, down)', codec: RecordFieldCodec::COORDINATES, removeWhenEmpty: true,
                displayDefault: '(standing body edge)'),
            new RecordField('columns', 'Columns', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '1'),
            new RecordField('rows', 'Rows', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '1'),
            new RecordField('frames', 'Frames', codec: RecordFieldCodec::CSV_INTEGERS, removeWhenEmpty: true, displayDefault: '0'),
            new RecordField('entryFrames', 'Movement Entry Frames', codec: RecordFieldCodec::CSV_INTEGERS, removeWhenEmpty: true),
            new RecordField('exitFrames', 'Movement Exit Frames', codec: RecordFieldCodec::CSV_INTEGERS, removeWhenEmpty: true),
            new RecordField('fps', 'Frames per Second', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '8'),
            new RecordField('loop', 'Loops', InputControlType::BOOLEAN, removeWhenEmpty: true, displayDefault: 'true'),
            new RecordField('restFrame', 'Rest Frame', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '0'),
            new RecordField('scaleSpan', 'Body Span', InputControlType::FLOAT, removeWhenEmpty: true),
            // Whether this pose's art paints its own shadow, where the battler's other art does not.
            new RecordField('bakedShadow', 'Art Paints Its Shadow', InputControlType::BOOLEAN, removeWhenEmpty: true,
                displayDefault: '(the battler\'s)'),
            // The playback entry, repeats included, a battle shows at the action's impact: the start of
            // its target phase. Chosen among the frames of a pose that plays once.
            new RecordField('impactFrame', 'Impact Entry', InputControlType::INTEGER, removeWhenEmpty: true,
                codec: RecordFieldCodec::POSE_IMPACT_ENTRY, displayDefault: '(none: its own clock)'),
        ];

        return new RecordSchema(
            key: $actors ? 'battler_actors' : 'battler_enemies',
            entryNoun: $actors ? 'actor battle art' : 'enemy battle art',
            storage: RecordStorage::LIST_FILE,
            relativePath: self::BATTLERS_PATH,
            fields: [
                // Set when the art is made for its battler, and never moved to another.
                new RecordField(BattlerBindingProjection::IDENTITY, $actors ? 'Actor' : 'Enemy', isReadOnly: true),
                RecordField::reference('artwork.image', 'Image', 'png_assets', allowsNone: true),
                new RecordField('artwork.pivot', 'Ground Point', codec: RecordFieldCodec::NORMALIZED_POINT, removeWhenEmpty: true, displayDefault: '0.5, 1 (bottom centre)'),
                new RecordField('strikePoint', 'Strike Point', codec: RecordFieldCodec::NORMALIZED_POINT, removeWhenEmpty: true,
                    displayDefault: '(near visible body edge)'),
                new RecordField('scale.relativeSize', 'Size', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('scale.sourceSpan', 'Body Span', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('scale.horizontal', 'Measured Across', InputControlType::BOOLEAN, removeWhenEmpty: true, displayDefault: 'false'),
                // How it meets the surface: its elevation in reference heights (positive rises, negative sinks below the
                // surface line), what is drawn where it meets it, and whether its art already paints its own shadow.
                new RecordField('grounding.elevation', 'Elevation', InputControlType::FLOAT, removeWhenEmpty: true,
                    displayDefault: $actors ? '0 (standing)' : '(the theme\'s for air enemies, else 0)'),
                new RecordField('grounding.contact', 'Surface Contact', options: array_column(BattlerContact::cases(), 'value'),
                    removeWhenEmpty: true, displayDefault: '(from habitat and elevation)'),
                new RecordField('grounding.bakedShadow', 'Art Paints Its Shadow', InputControlType::BOOLEAN, removeWhenEmpty: true,
                    displayDefault: 'false'),
                new RecordField('grounding.contactWidth', 'Contact Width', InputControlType::FLOAT, removeWhenEmpty: true,
                    displayDefault: '1 (the theme\'s)'),
                new RecordField('grounding.contactOpacity', 'Contact Strength', InputControlType::FLOAT, removeWhenEmpty: true,
                    displayDefault: '1 (the theme\'s)'),
            ],
            labelKey: BattlerBindingProjection::IDENTITY,
            identityKey: BattlerBindingProjection::IDENTITY,
            blank: [BattlerBindingProjection::IDENTITY => ''],
            projection: new BattlerBindingProjection($side),
            subLists: [
                // Each role the battle shows the battler in, a still or a
                // sheet of frames, keyed by role as the file keys it.
                new RecordSubList(
                    key: 'poses',
                    prefix: 'pose',
                    singular: 'pose',
                    fields: [
                        new RecordField('role', 'Role', options: array_map(static fn(BattlePoseRole $role): string => $role->value, BattlePoseRole::cases())),
                        ...$poseFields,
                    ],
                    blank: ['role' => BattlePoseRole::IDLE->value, 'image' => ''],
                    heading: 'Poses',
                    removeWhenEmpty: true,
                    keyField: 'role',
                ),
                new RecordSubList(
                    key: 'actionPoses',
                    prefix: 'actionPose',
                    singular: 'action pose',
                    fields: [
                        RecordField::reference('animationId', 'Animation', 'animation_ids'),
                        ...array_filter($poseFields, static fn(RecordField $field): bool => $field->key !== 'loop'),
                        new RecordField('guardFrame', 'Flash-step Guard Cell', InputControlType::INTEGER, removeWhenEmpty: true),
                        new RecordField('farPose.minDistance', 'Far Pose Distance (Arena Diagonals)', InputControlType::FLOAT, removeWhenEmpty: true),
                        new RecordField('farPose.frames', 'Far Pose Frames', codec: RecordFieldCodec::CSV_INTEGERS, removeWhenEmpty: true),
                        new RecordField('farPose.reach', 'Far Pose Reach (Forward, Down)', codec: RecordFieldCodec::COORDINATES, removeWhenEmpty: true),
                        new RecordField('farPose.pivot', 'Far Pose Ground Point', codec: RecordFieldCodec::NORMALIZED_POINT, removeWhenEmpty: true),
                    ],
                    blank: ['animationId' => '', 'image' => '', 'loop' => false, 'impactFrame' => 0],
                    nestedLists: ['*' => new RecordSubList(
                        key: 'arrivalPoses',
                        prefix: 'arrivalPose',
                        singular: 'arrival pose',
                        fields: [
                            new RecordField('minAngle', 'Minimum Angle (Degrees)', InputControlType::FLOAT),
                            new RecordField('maxAngle', 'Maximum Angle (Degrees)', InputControlType::FLOAT),
                            new RecordField('frames', 'Frames', codec: RecordFieldCodec::CSV_INTEGERS),
                            new RecordField('reach', 'Reach (Forward, Down)', codec: RecordFieldCodec::COORDINATES),
                            new RecordField('pivot', 'Ground Point', codec: RecordFieldCodec::NORMALIZED_POINT, removeWhenEmpty: true),
                        ],
                        blank: ['minAngle' => '', 'maxAngle' => '', 'frames' => [], 'reach' => []],
                        heading: 'Arrival Poses by Angle',
                        removeWhenEmpty: true,
                    )],
                    heading: 'Action Poses',
                    removeWhenEmpty: true,
                    keyField: 'animationId',
                ),
            ],
            saveCheck: self::checkBattlerBindings(...),
            identityGiven: true,
        );
    }

    /**
     * The battle scale's reference: the actor every battler's size is
     * measured against, and how tall that actor stands in arena units.
     */
    private static function battleScaleReference(): RecordSchema
    {
        return new RecordSchema(
            key: 'battle_scale',
            entryNoun: 'battle scale',
            storage: RecordStorage::LIST_FILE,
            relativePath: self::BATTLERS_PATH,
            fields: [
                RecordField::reference('reference.actor', 'Reference Actor', 'actor_ids', allowsNone: true),
                new RecordField('reference.height', 'Reference Height', InputControlType::FLOAT, removeWhenEmpty: true),
            ],
            labelKey: 'reference.actor',
            identityKey: null,
            projection: new WholeFileProjection(['reference']),
            saveCheck: self::checkBattlerBindings(...),
        );
    }

    /**
     * Why the battle could not read battler bindings as they would be
     * saved, or null when it can: the Engine reads them, and binds them
     * beside the battlers the project's battle presentation code registers,
     * refusing an identity both own.
     *
     * @param array<array-key, mixed> $whole The bindings file as it would be written.
     */
    public static function checkBattlerBindings(array $whole, string $projectRoot): ?string
    {
        $assets = rtrim($projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'assets';
        try {
            $bindings = BattlerBindings::getFromArray($whole, $assets);
            BattlePresentationCatalog::loadCode($assets)?->bindBattlers($bindings);
        } catch (\InvalidArgumentException|\RuntimeException $error) {
            return sprintf('The battle could not read %s as it would be saved: %s', BattlerBindings::FILE, $error->getMessage());
        }

        return null;
    }

    /**
     * The shared read-only fields every inventory entry displays.
     *
     * Equipment is shown everywhere by the one icon of its type (one for all
     * swords, one for all daggers), from the theme; an equipment entry's own
     * `icon` is legacy compatibility data, shown and kept exactly as written
     * but no longer a presentation choice to edit. A consumable keeps its own.
     *
     * @param bool $isEquipment Whether the entry is equipment.
     * @return RecordField[]
     */
    private static function inventoryFields(bool $isEquipment = false): array
    {
        return [
            // Identity. The id is what a save, an alias and every reference
            // resolve to, so it is shown and never edited after creation:
            // nothing that names it would follow a rename.
            new RecordField('id', 'Id', isReadOnly: true),
            new RecordField('name', 'Name'),
            new RecordField('description', 'Description'),
            $isEquipment
                ? new RecordField('icon', 'Legacy Icon (type icon shown)', isReadOnly: true)
                : new RecordField('icon', 'Icon'),
            // Compatibility references an older save may still name.
            new RecordField('aliases', 'Aliases', codec: RecordFieldCodec::CSV_LIST, removeWhenEmpty: true),
            // Policy
            new RecordField(
                'userType',
                'Who May Use It',
                options: array_map(static fn(ItemUserType $type): string => $type->value, ItemUserType::cases()),
                removeWhenEmpty: true,
                displayDefault: ItemUserType::ALL->value,
            ),
            // What a record leaves out reads as the Engine's default for its kind.
            RecordField::boolean('isKeyItem', 'Key Item', displayDefault: 'false'),
            RecordField::boolean('consumable', 'Consumable', displayDefault: $isEquipment ? 'false' : 'true'),
            // Trade
            new RecordField('price', 'Price', InputControlType::INTEGER),
            RecordField::boolean('sellable', 'Sellable', removeWhenEmpty: false, displayDefault: 'true'),
            new RecordField('sellRateBasisPoints', 'Sell Rate (basis points)', InputControlType::INTEGER, step: 500, displayDefault: '5000'),
            // Stock
            new RecordField('quantity', 'Quantity', InputControlType::INTEGER, displayDefault: '1'),
            // Project-owned vocabularies: the engine reads these as plain
            // strings a project gives meaning to, so they are typed rather
            // than chosen from a list this code would have to invent.
            new RecordField('availability', 'Availability', displayDefault: 'ordinary'),
            new RecordField('acquisitionPolicy', 'Acquisition Policy', removeWhenEmpty: true),
        ];
    }

    /**
     * Returns the stable id a new inventory definition is created under.
     *
     * A definition's id is its identity for saves, aliases and every
     * reference, so a new one gets an explicit id derived from its name
     * rather than falling back to the engine's legacy slug, which two
     * records created in the same session would share.
     *
     * @param string $prefix The namespace the kind of definition uses.
     * @param string $name The display name.
     * @return string The id.
     */
    private static function inventoryDefinitionId(string $prefix, string $name): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($name))), '-');

        return sprintf('%s.%s', $prefix, $slug === '' ? 'definition' : $slug);
    }

    /**
     * Every canonical parameter a piece of equipment may change.
     *
     * The engine's `ParameterChanges` is one shape for weapons and armor
     * alike, so both author all of it: a shield that grants attack and a
     * sword that grants defence are both things a project may want. A
     * parameter the record leaves out changes nothing, so clearing a row
     * removes it rather than writing a zero.
     *
     * @return RecordField[]
     */
    private static function parameterChangeFields(): array
    {
        return [
            new RecordField('parameterChanges.attack', 'Attack', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('parameterChanges.defence', 'Defence', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('parameterChanges.magicAttack', 'Magic Attack', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('parameterChanges.magicDefence', 'Magic Defence', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('parameterChanges.speed', 'Speed', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('parameterChanges.grace', 'Grace', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('parameterChanges.evasion', 'Evasion', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('parameterChanges.totalHp', 'Max HP', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('parameterChanges.totalMp', 'Max MP', InputControlType::INTEGER, removeWhenEmpty: true),
        ];
    }

    /**
     * The fields every piece of equipment adds to the base inventory ones.
     *
     * `semanticSlot` is what the runtime equips by; the PHP class alone is not
     * enough, which is why a shield has to say so. Form, size and material
     * are project-owned words the engine only stores.
     *
     * @param EquipmentSlotType $defaultSlot The slot this kind of equipment is equipped to unless it says otherwise.
     * @param RecordField[] $typeAndStats The type row and the stat rows this kind of equipment has.
     * @return RecordField[]
     */
    private static function equipmentFields(EquipmentSlotType $defaultSlot, array $typeAndStats): array
    {
        return [
            ...self::inventoryFields(isEquipment: true),
            // Slot and kind; a record leaves out the slot its kind defaults to.
            new RecordField(
                'semanticSlot',
                'Slot',
                options: array_map(static fn(EquipmentSlotType $slot): string => $slot->value, EquipmentSlotType::cases()),
                removeWhenEmpty: true,
                displayDefault: $defaultSlot->value,
            ),
            ...$typeAndStats,
            // Shape
            new RecordField('form', 'Form', removeWhenEmpty: true),
            new RecordField('size', 'Size', removeWhenEmpty: true),
            new RecordField('material', 'Material', removeWhenEmpty: true),
            // Elements
            new RecordField('element', 'Attack Element', reference: 'elements', allowsNone: true),
            new RecordField('elementAffinities', 'Elemental Wards', codec: RecordFieldCodec::AFFINITIES),
            // Bounded modifiers: the runtime accepts -100 through 100.
            new RecordField('accuracyModifier', 'Accuracy Modifier', InputControlType::INTEGER, step: 5),
            new RecordField('criticalModifier', 'Critical Modifier', InputControlType::INTEGER, step: 5),
            // A typed property a project defines and the runtime passes on.
            new RecordField('specialProperty.type', 'Special Property', removeWhenEmpty: true),
            // What the property is worth is the project's own vocabulary,
            // so the parameters are authored as typed pairs rather than
            // being left unauthorable or given a schema of the editor's.
            new RecordField(
                'specialProperty.parameters',
                'Property Parameters',
                codec: RecordFieldCodec::KEY_VALUES,
                removeWhenEmpty: true,
                displayDefault: 'name=value, name=value',
            ),
        ];
    }

    /**
     * The schema for a map's NPCs, edited in the map's Inspector.
     *
     * Every field the engine's `NpcManager::configure()` reads, in the groups
     * an author thinks in. The id is what routes and diagnostics name; it is
     * edited through {@see \Ichiloto\Editor\Field\NpcAuthoring::setId()},
     * which refuses while anything names it, since nothing that names it
     * follows a rename. Dialogue is edited as conditional variants -- the runtime's
     * own model, of which plain pages are the one-variant case with no
     * conditions -- so the settings pane and the game agree about what a
     * given entry means. Scripts are the shared event-command list.
     *
     * @return RecordSchema The schema.
     */
    public static function mapNpcs(bool $graphical = false, ?ScriptCommandCatalog $commands = null): RecordSchema
    {
        $fields = [
                // Identity
                new RecordField('id', 'Id'),
                new RecordField('name', 'Name'),
                // Placement
                new RecordField('x', 'X', InputControlType::INTEGER),
                new RecordField('y', 'Y', InputControlType::INTEGER),
                // Appearance
                new RecordField('sprite', 'Sprite', displayDefault: '@'),
                new RecordField('sprites.north', 'Facing North', removeWhenEmpty: true),
                new RecordField('sprites.south', 'Facing South', removeWhenEmpty: true),
                new RecordField('sprites.east', 'Facing East', removeWhenEmpty: true),
                new RecordField('sprites.west', 'Facing West', removeWhenEmpty: true),
                // Movement
                new RecordField('movement', 'Movement', options: ProjectNpc::MOVEMENTS, displayDefault: 'fixed'),
                // RPG Maker's Direction Fix: false (the default) is not written.
                RecordField::boolean('directionFix', 'Direction Fix', displayDefault: 'false'),
                // The heading it stands with when its map loads; cleared, it is absent and stands facing south.
                new RecordField('facing', 'Stands Facing', options: ProjectNpc::DIRECTIONS, removeWhenEmpty: true, displayDefault: 'south'),
                new RecordField('wanderArea.x', 'Wander X', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('wanderArea.y', 'Wander Y', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('wanderArea.width', 'Wander Width', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('wanderArea.height', 'Wander Height', InputControlType::INTEGER, removeWhenEmpty: true),
                // Visibility
                new RecordField('conditions', 'Visible When', removeWhenEmpty: true, codec: RecordFieldCodec::CONDITIONS),
                // Cue of an NPC whose only page is its top-level script: the
                // same guidance an event shows, drawn above the NPC. Pages
                // otherwise carry their own cue. No symbol, no cue.
                ...self::cueFields(),
                // Completion writes
                new RecordField('sets', 'After Talking', removeWhenEmpty: true, codec: RecordFieldCodec::WORLD_WRITES),
        ];

        return new RecordSchema(
            key: 'map_npcs',
            entryNoun: 'NPC',
            storage: RecordStorage::MAP_OWNED,
            relativePath: '',
            fields: $fields,
            // The bed an NPC rests in; its rows past the bed object exist once it has one.
            fieldsFor: static fn(array $npc): array => [...$fields, ...NpcBedFields::getFields($npc, $graphical)],
            prepareEdit: static fn(array $npc, string $field, array $before = []): array => NpcBedFields::prepareEdit($npc, $field, $before),
            labelKey: 'name',
            identityKey: 'id',
            blank: [
                'name' => 'New NPC',
                'sprite' => '@',
                'x' => 0,
                'y' => 0,
                'movement' => 'fixed',
                'dialogue' => [['text' => 'Hello.']],
            ],
            subList: self::dialogueVariantList(
                // The runtime titles a page with its `name`, the NPC's own
                // when the key is absent, and no title at all for ''. Both
                // are choices, by meaning, never a name retyped that goes
                // stale on rename.
                RecordField::reference(
                    'name',
                    'Speaker',
                    'actors',
                    allowsNone: true,
                    noneLabel: "(the NPC's name)",
                    blankLabel: '(No speaker)',
                ),
                DialogueLineSpeaker::forNpcLine(),
                ['text' => 'Something to say.'],
                // A page's own script, edited as a frame like a branch arm.
                ['script' => 'Script'],
                // An NPC's dialogue variants are its interaction pages ({@see \Ichiloto\Engine\Field\NpcPages}):
                // a page may instead run a shared event script or a Cinematic,
                // run once, stage other speakers and show its own cue.
                singular: 'page',
                pageFields: [
                    ...self::cueFields(),
                    new RecordField('scriptId', 'Event Script', removeWhenEmpty: true, reference: 'common_events', allowsNone: true),
                    new RecordField('cinematicId', 'Cinematic', removeWhenEmpty: true, reference: 'cinematics', allowsNone: true),
                    // Absent reads as the Engine's default: the page repeats.
                    new RecordField('reusable', 'Repeats', InputControlType::BOOLEAN, ['false', 'true'], displayDefault: 'true'),
                    // Names a one-shot page's saved completion.
                    new RecordField('id', 'Page Id', removeWhenEmpty: true),
                    new RecordField('speakers', 'Staged Speakers', removeWhenEmpty: true, codec: RecordFieldCodec::CSV_TOKENS),
                ],
            ),
            // The NPC's inline script: the shared command vocabulary, in a
            // frame. The runtime runs it INSTEAD of dialogue when non-empty.
            commandLists: ['script' => self::eventCommandList('script', $graphical, commands: $commands)],
            // Named destinations commit_npc_placement saves, beside the pages.
            subLists: [NpcPlacementFields::getList($graphical)],
        );
    }

    /**
     * Returns one map event as a record pane ({@see \Ichiloto\Editor\Events\EventRecordPane}).
     *
     * Every map event shares one envelope ({@see \Ichiloto\Engine\Events\MapEventDefinition}):
     * the conditions that make it available, the message shown while they
     * do not hold, the writes made when it completes, and the conditions
     * that delay its cue. They are offered on every event and written only
     * when set. A Dialogue event also says who is talked to and speaks
     * conditional pages, the same variants an NPC speaks; a Story Script
     * runs an inline script with the shared command vocabulary. The pane
     * lifts those two out of `data` so they edit as an NPC's do.
     *
     * @param string|null $className The event's trigger class.
     */
    public static function mapEvent(?string $className, bool $graphical = false, ?ScriptCommandCatalog $commands = null): RecordSchema
    {
        $className = $className === null ? null : ltrim($className, '\\');
        $dialogue = $className === DialogueEventTrigger::class;

        return new RecordSchema(
            key: 'map_event',
            entryNoun: 'event',
            storage: RecordStorage::MAP_OWNED,
            relativePath: '',
            fields: [
                new RecordField('conditions', 'Available When', removeWhenEmpty: true, codec: RecordFieldCodec::CONDITIONS),
                new RecordField('whenBlocked', 'When Blocked', removeWhenEmpty: true),
                new RecordField('sets', 'Then Set', removeWhenEmpty: true, codec: RecordFieldCodec::WORLD_WRITES),
                new RecordField('cue.conditions', 'Cue When', removeWhenEmpty: true, codec: RecordFieldCodec::CONDITIONS),
                // Who a talk-to quest objective counts as talked to; the
                // runtime falls back to the first speaker's name.
                // Empty, it is not written.
                ...($dialogue ? [new RecordField('npcId', 'Talk-To Id', removeWhenEmpty: true)] : []),
            ],
            labelKey: 'class',
            identityKey: null,
            // A map Dialogue event's page names its speaker as a text command does.
            subList: $dialogue ? self::dialogueVariantList(
                new RecordField('name', 'Speaker'),
                DialogueLineSpeaker::forText(),
                ['name' => '', 'text' => 'Something to say.'],
            ) : null,
            commandLists: $className !== null && is_a($className, ScriptEventTrigger::class, true)
                ? ['script' => self::eventCommandList('script', $graphical, commands: $commands)]
                : [],
        );
    }

    /**
     * Returns conditional dialogue as the Engine's ConditionalDialogue reads
     * it: variants, the first whose conditions hold spoken, each with the
     * writes it makes and its lines. One mechanism for every speaker that
     * has them; only how a line names its speaker, and which command lists a
     * variant may run, differ.
     *
     * @param RecordField $speaker The line field naming who speaks.
     * @param DialogueLineSpeaker $speakerRule How a line's emotion finds its speaker.
     * @param array<string, mixed> $blankLine A new line.
     * @param array<string, string> $commandArms The command lists a variant runs, key => label.
     */
    private static function dialogueVariantList(RecordField $speaker, DialogueLineSpeaker $speakerRule, array $blankLine, array $commandArms = [],
        string $singular = 'dialogue variant', array $pageFields = []): RecordSubList
    {
        return new RecordSubList(
            key: 'dialogue',
            prefix: 'variant',
            singular: $singular,
            fields: [
                new RecordField('conditions', 'When', removeWhenEmpty: true, codec: RecordFieldCodec::CONDITIONS),
                new RecordField('sets', 'Then Set', removeWhenEmpty: true, codec: RecordFieldCodec::WORLD_WRITES),
                ...$pageFields,
            ],
            blank: ['lines' => [$blankLine]],
            nestedLists: [
                '*' => new RecordSubList(
                    key: 'lines',
                    prefix: 'line',
                    singular: 'line',
                    fields: [$speaker, RecordField::emotion($speakerRule), new RecordField('text', 'Text')],
                    blank: $blankLine,
                ),
            ],
            commandArms: $commandArms,
        );
    }

    /**
     * Returns the rows of a cue, the Engine's EventCue contract: symbol,
     * colour, the conditions delaying it and its authored kind.
     *
     * @return list<RecordField>
     */
    private static function cueFields(): array
    {
        return [
            new RecordField('cue.symbol', 'Cue Symbol', removeWhenEmpty: true),
            new RecordField('cue.color', 'Cue Colour', options: FieldCueFields::COLORS, removeWhenEmpty: true, displayDefault: 'bright-yellow'),
            new RecordField('cue.maxDistance', 'Cue Range (0..64 steps)', InputControlType::INTEGER,
                removeWhenEmpty: true, displayDefault: '(unlimited)'),
            new RecordField('cue.conditions', 'Cue When', removeWhenEmpty: true, codec: RecordFieldCodec::CONDITIONS),
        ];
    }

    /**
     * Returns the event-command list under a payload key.
     *
     * One command vocabulary, one editor: event scripts hold it under
     * `commands`, an NPC's inline script under `script`, and a dialogue
     * variant's under `script` too. Every surface that runs the interpreter
     * edits the same list the same way.
     *
     * @param string $key The payload key holding the list.
     * @return RecordSubList The command list.
     */
    public static function eventCommandList(string $key, bool $graphical = false, EventExecutionScope $scope = EventExecutionScope::FIELD,
        ?ScriptCommandCatalog $commands = null): RecordSubList
    {
        $types = self::getEventCommandTypes($scope, $commands);
        $offered = static fn(array $byType): array => array_intersect_key($byType, array_flip($types));

        return new RecordSubList(
            key: $key,
            prefix: 'command',
            singular: 'command',
            fields: [
                new RecordField('type', 'Type', options: $types),
            ],
            blank: ['type' => 'text', 'name' => '', 'text' => 'Something happens.'],
            // A scope offers only the commands its scripts may run: a battle page never shows a transfer.
            variants: $offered(self::eventCommandVariants($graphical, $commands)),
            variantKey: 'type',
            nestedLists: $offered([
                'move_route' => static fn(array $entry): ?RecordSubList => MovementRouteFields::getPointList($entry, graphical: $graphical),
                ...self::getRegisteredCommandLists($graphical, $commands),
            ]),
            variantArms: $offered(StorybookPlaybackFields::getCommandArms()),
            prepareEdit: static fn(array $entry, string $field): array => MovementRouteFields::prepareEdit(
                InnPresentationFields::prepareEdit($entry, $field, $commands), $field),
        );
    }

    /**
     * Returns the steps of a movement route: the one nested list every
     * route-bearing command edits the same way.
     */
    public static function routeStepList(): RecordSubList
    {
        return new RecordSubList(
            key: 'steps',
            prefix: 'step',
            singular: 'route step',
            fields: [
                new RecordField('direction', 'Direction', options: ['up', 'down', 'left', 'right']),
                new RecordField('count', 'Count', InputControlType::INTEGER),
                RecordField::boolean('faceOnly', 'Face Only'),
                new RecordField('seconds', 'Seconds', InputControlType::FLOAT, removeWhenEmpty: true),
            ],
            blank: ['direction' => 'down', 'count' => 1, 'faceOnly' => false],
        );
    }

    /**
     * Returns the cinematic category the Cutscenes workspace edits. Not a
     * Database category: it is not listed by all().
     */
    public static function cinematics(): RecordSchema
    {
        return CutsceneSchemas::cinematics();
    }

    /**
     * Returns the summon category the Cutscenes workspace edits. Not a
     * Database category: it is not listed by all().
     */
    public static function summons(): RecordSchema
    {
        return CutsceneSchemas::summons();
    }

    /**
     * Returns the effect timeline category the Cutscenes workspace edits.
     * Not a Database category: it is not listed by all().
     */
    public static function effects(): RecordSchema
    {
        return CutsceneSchemas::effects();
    }

    /**
     * Returns the per-type field sets for event-script commands.
     *
     * Nested arms (`choice.options`, `branch.then`/`else`) are shown as
     * read-only counts: flattening a tree into one settings pane would be
     * unreadable, and silently dropping it on save would be worse.
     *
     * @return array<string, RecordField[]|Closure(array<string, mixed>): RecordField[]>
     */
    public static function eventCommandVariants(bool $graphical = false, ?ScriptCommandCatalog $commands = null): array
    {
        return [
            'text' => [
                new RecordField('name', 'Speaker', removeWhenEmpty: false),
                RecordField::emotion(DialogueLineSpeaker::forText()),
                new RecordField('text', 'Text'),
            ],
            'choice' => [
                new RecordField('prompt', 'Prompt', removeWhenEmpty: true),
                new RecordField('title', 'Title', removeWhenEmpty: true),
                // Who is asking, as the Engine reads it: answers to someone are a list, the party's own decision is
                // buttons. Left unset, the choice is a decision.
                new RecordField('kind', 'Kind', options: ['', ...array_column(ChoiceKind::cases(), 'value')],
                    removeWhenEmpty: true, displayDefault: '(' . ChoiceKind::DECISION->value . ')'),
                // Options become their own rows and frames; see
                // ProjectRecordDatabase::describeSubEntryFields.
            ],
            'wait' => [
                new RecordField('seconds', 'Seconds', InputControlType::FLOAT),
            ],
            'set_switch' => [
                new RecordField('name', 'Switch'),
                RecordField::boolean('value', 'Value', removeWhenEmpty: false),
            ],
            'set_variable' => [
                new RecordField('name', 'Variable'),
                new RecordField('op', 'Operation', options: ['set', 'add']),
                new RecordField('value', 'Value'),
            ],
            'record_event' => [
                new RecordField('name', 'Story Event'),
            ],
            'give_item' => [
                // The interpreter hands this to the item store, which holds
                // everything in items.php.
                RecordField::reference('item', 'Item', 'inventory'),
                new RecordField('quantity', 'Quantity', InputControlType::INTEGER),
            ],
            'give_gold' => [
                new RecordField('amount', 'Amount', InputControlType::INTEGER),
            ],
            'recover_party' => [],
            'play_sound' => [
                RecordField::reference('sound', 'Sound', 'sfx'),
            ],
            'play_music' => [
                RecordField::reference('music', 'Music', 'bgm'),
            ],
            // A story conversation, chosen among the project's current Skits by stable id.
            SkitPlaybackFields::getCommandType() => SkitPlaybackFields::getCommandFields(),
            // An illustrated read-only book, chosen among the project's storybooks by stable id.
            StorybookPlaybackFields::getCommandType() => StorybookPlaybackFields::getCommandFields(),
            'accept_quest' => [
                RecordField::reference('id', 'Quest', 'quests'),
            ],
            // Runs another event script, chosen as cinematics choose theirs.
            'common_event' => [
                RecordField::reference('id', 'Event Script', 'common_events'),
            ],
            'move_player' => [
                new RecordField('x', 'X', InputControlType::INTEGER),
                new RecordField('y', 'Y', InputControlType::INTEGER),
            ],
            // The runtime owns which knowledge operations exist, and each one
            // reads its own fields. Everything optional drops out when empty,
            // so a discover command does not carry an unused observation.
            // The operation chooses the shape: each one asks for exactly
            // what the runtime reads for it, and for nothing else.
            'knowledge' => static fn(array $entry): array => [
                new RecordField(
                    'operation',
                    'Operation',
                    options: KnowledgeCommandShape::operations(),
                ),
                ...KnowledgeCommandShape::fieldsFor(strval($entry['operation'] ?? '')),
            ],
            'move_route' => MovementRouteFields::getFields(...),
            'transfer' => [
                RecordField::reference('map', 'Map', 'maps'),
                new RecordField('x', 'X', InputControlType::INTEGER),
                new RecordField('y', 'Y', InputControlType::INTEGER),
            ],
            MapDoorReference::COMMAND => self::getDoorTransferFields(),
            'start_battle' => [
                RecordField::reference('troop', 'Troop', 'troops'),
                new RecordField('resultVariable', 'Result Variable', removeWhenEmpty: true),
                new RecordField('defeatPolicy', 'Defeat Policy', options: ['game_over', 'continue'], removeWhenEmpty: true),
                new RecordField('escapePolicy', 'Escape Policy', options: ['allowed', 'forbidden'], removeWhenEmpty: true),
                // Reserves replace a wiped-out frontline only where an encounter opts in.
                new RecordField('reservePolicy', 'Reserve Policy', options: ['none', 'replace_after_wipeout'], removeWhenEmpty: true, displayDefault: 'none'),
            ],
            'branch' => [
                new RecordField('conditions', 'Conditions', codec: RecordFieldCodec::CONDITIONS),
                // The arms become frames; see describeSubEntryFields.
            ],
            ...self::getRegisteredCommandVariants($graphical, $commands),
        ];
    }

    /**
     * Returns every command type a script may hold: the interpreter's
     * built-in vocabulary, then the commands the Engine and the open project
     * register.
     *
     * @return list<string>
     */
    /**
     * A `transfer_through_door`'s rows, in field scripts and cinematics alike:
     * the door owns where the player arrives and faces, so the command names
     * the door's map and the door, chosen among that map's doors, never
     * coordinates ({@see \Ichiloto\Editor\Maps\MapDoors}).
     *
     * @return list<RecordField>
     */
    public static function getDoorTransferFields(): array
    {
        return [
            RecordField::reference('map', 'Door On Map', 'maps'),
            new RecordField('event', 'Door', options: [''], displayDefault: '(choose a door)',
                entryChoices: ReferenceCatalog::MAP_DOORS, entryChoicesSelector: 'map'),
        ];
    }

    public static function getEventCommandTypes(EventExecutionScope $scope = EventExecutionScope::FIELD,
        ?ScriptCommandCatalog $commands = null): array
    {
        return [
            ...array_values(array_filter(self::EVENT_COMMAND_TYPES, $scope->allowsBuiltInCommand(...))),
            ...self::getRegisteredCommandTypes($scope, $commands),
        ];
    }

    /**
     * Returns the registered command types scripts in the scope may use: a
     * battle page's `concede` is never offered to a field script.
     *
     * @return list<string>
     */
    public static function getRegisteredCommandTypes(EventExecutionScope $scope = EventExecutionScope::FIELD,
        ?ScriptCommandCatalog $commands = null): array
    {
        return array_values(array_keys(array_filter(($commands ?? ScriptCommandRegistry::getCatalog())->definitions,
            static fn(ScriptCommandDefinition $definition): bool => $definition->runsIn($scope))));
    }

    /**
     * Returns the field sets of the registered commands, read from their
     * declarations.
     *
     * A command's first list field is edited as its entries, like a route's
     * steps; any further list field is shown read-only and kept as written.
     *
     * @return array<string, RecordField[]|Closure(array): list<RecordField>>
     */
    public static function getRegisteredCommandVariants(bool $graphical = false, ?ScriptCommandCatalog $commands = null): array
    {
        $variants = [];

        foreach (($commands ?? ScriptCommandRegistry::getCatalog())->definitions as $type => $definition) {
            $listField = self::findRegisteredListField($definition);
            $getFields = static function (array $entry) use ($definition, $listField, $graphical): array {
                $fields = [];
                foreach ($definition->fields as $field) {
                    if ($field === $listField) { continue; }
                    if ($field->reference === ScriptCommandReference::STAGE_TIMELINE) {
                        $value = $entry;
                        foreach (explode('.', $field->key) as $segment) { $value = is_array($value) ? ($value[$segment] ?? null) : null; }
                        array_push($fields, ...InnPresentationFields::getFields($value, $field->key, $field->label, $graphical));
                    } else {
                        array_push($fields, ...($field->kind === ScriptCommandFieldKind::LIST
                            ? [new RecordField($field->key, $field->label, isReadOnly: true)] : self::describeRegisteredField($field, $definition->fields)));
                    }
                }
                return $fields;
            };
            $variants[$type] = array_any($definition->fields, static fn(ScriptCommandField $field): bool => $field->reference === ScriptCommandReference::STAGE_TIMELINE)
                ? $getFields : $getFields([]);
        }

        return $variants;
    }

    /**
     * Returns the entries list of each registered command that has one.
     *
     * @return array<string, RecordSubList|Closure(array): ?RecordSubList>
     */
    public static function getRegisteredCommandLists(bool $graphical = false, ?ScriptCommandCatalog $commands = null): array
    {
        $lists = [];

        foreach (($commands ?? ScriptCommandRegistry::getCatalog())->definitions as $type => $definition) {
            $listField = self::findRegisteredListField($definition);

            if ($listField === null) {
                $stageField = array_find($definition->fields, static fn(ScriptCommandField $field): bool => $field->reference === ScriptCommandReference::STAGE_TIMELINE);
                if ($graphical && $stageField !== null) {
                    $lists[$type] = static function (array $entry) use ($stageField): ?RecordSubList {
                        $value = $entry;
                        foreach (explode('.', $stageField->key) as $segment) { $value = is_array($value) ? ($value[$segment] ?? null) : null; }
                        return InnPresentationFields::getBindingList($value, $stageField->key);
                    };
                }
                continue;
            }

            $lists[$type] = new RecordSubList(
                key: $listField->key,
                // Settings ids read the prefix up to the entry number, so it
                // holds letters alone.
                prefix: lcfirst(implode('', array_map(ucfirst(...), preg_split('/[^A-Za-z]+/', $listField->key, flags: PREG_SPLIT_NO_EMPTY) ?: ['entry']))),
                singular: strtolower($listField->label) . ' entry',
                fields: array_merge(...array_map(static fn(ScriptCommandField $field): array => self::describeRegisteredField($field, $listField->fields),
                    $listField->fields)),
                blank: self::getRegisteredBlankEntry($listField->fields[0]),
            );
        }

        return $lists;
    }

    /** The list field a registered command's entries are edited from: its first. */
    private static function findRegisteredListField(ScriptCommandDefinition $definition): ?ScriptCommandField
    {
        foreach ($definition->fields as $field) {
            if ($field->kind === ScriptCommandFieldKind::LIST) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Describes one declared field as the settings it is edited through. An
     * optional text, reference or number drops out when cleared, so the
     * project's handler decides what its absence means; a number the author
     * sets is kept, zero included. Flags keep what the author sets.
     *
     * @param list<ScriptCommandField> $siblings The fields declared beside it, which a placement's NPC is among.
     * @return RecordField[]
     */
    private static function describeRegisteredField(ScriptCommandField $field, array $siblings): array
    {
        return match ($field->kind) {
            ScriptCommandFieldKind::TEXT => [new RecordField($field->key, $field->label, removeWhenEmpty: ! $field->required)],
            // An absent optional number reads as blank, so a typed 0 is a value of its own, never its absence.
            ScriptCommandFieldKind::INTEGER => [new RecordField($field->key, $field->label, InputControlType::INTEGER,
                removeWhenEmpty: ! $field->required, displayDefault: $field->required ? null : '')],
            ScriptCommandFieldKind::NUMBER => [new RecordField($field->key, $field->label, InputControlType::FLOAT,
                removeWhenEmpty: ! $field->required, displayDefault: $field->required ? null : '')],
            ScriptCommandFieldKind::BOOLEAN => [RecordField::boolean($field->key, $field->label, removeWhenEmpty: false)],
            ScriptCommandFieldKind::OPTION => [new RecordField($field->key, $field->label, options: $field->options, removeWhenEmpty: ! $field->required)],
            ScriptCommandFieldKind::REFERENCE => [self::describeRegisteredReference($field, $siblings)],
            ScriptCommandFieldKind::POSITION => [
                new RecordField("{$field->key}.x", "{$field->label} X", InputControlType::INTEGER),
                new RecordField("{$field->key}.y", "{$field->label} Y", InputControlType::INTEGER),
            ],
            ScriptCommandFieldKind::LIST => [new RecordField($field->key, $field->label, isReadOnly: true)],
        };
    }

    /**
     * Describes a declared reference field by where its values come from. A
     * kind this Editor does not know stays editable as plain text, labelled
     * as such, and validation reports each command that uses it; it never
     * stops the schema, and so the project, from loading. An NPC placement is
     * chosen among the placements of the NPC its command's NPC field selects;
     * a declaration naming no single NPC beside it is kept as typed too.
     *
     * @param list<ScriptCommandField> $siblings The fields declared beside it.
     */
    private static function describeRegisteredReference(ScriptCommandField $field, array $siblings): RecordField
    {
        $source = ScriptReferenceSource::forReference($field->reference
            ?? throw new LogicException("Reference field {$field->key} names no resource."));

        return match ($source->scope) {
            // A troop member is the owning troop's own, never a project resource.
            ScriptReferenceScope::OWNING_TROOP => RecordField::troopMember($field->key, $field->label, $field->required),
            ScriptReferenceScope::PROJECT, ScriptReferenceScope::CURRENT_MAP, ScriptReferenceScope::CURRENT_CINEMATIC => RecordField::reference(
                $field->key,
                $field->label,
                $source->category ?? throw new LogicException("Reference field {$field->key} has no picker category."),
                allowsNone: ! $field->required,
            ),
            ScriptReferenceScope::SELECTED_NPC => ($npc = ScriptReferenceSource::findSelectingNpcField($field, $siblings)) === null
                ? new RecordField($field->key, sprintf('%s (typed: no NPC field beside it)', $field->label), removeWhenEmpty: ! $field->required)
                : RecordField::npcPlacement($field->key, $field->label, substr($npc->key, (int) strrpos('.' . $npc->key, '.')), $field->required),
            ScriptReferenceScope::UNSUPPORTED => new RecordField($field->key, sprintf('%s (typed: unknown reference kind %s)', $field->label, $source->reference->value),
                removeWhenEmpty: ! $field->required),
        };
    }

    /**
     * Returns a fresh list entry: its first field, empty, so the entry is a
     * keyed record from the start and validation names what it still needs.
     *
     * @return array<string, mixed>
     */
    private static function getRegisteredBlankEntry(ScriptCommandField $field): array
    {
        $value = match ($field->kind) {
            ScriptCommandFieldKind::INTEGER => 0,
            ScriptCommandFieldKind::NUMBER => 0.0,
            ScriptCommandFieldKind::BOOLEAN => false,
            ScriptCommandFieldKind::OPTION => $field->options[0] ?? '',
            ScriptCommandFieldKind::POSITION => ['x' => 0, 'y' => 0],
            default => '',
        };
        $entry = [];
        $target = &$entry;

        foreach (explode('.', $field->key) as $segment) {
            $target[$segment] = [];
            $target = &$target[$segment];
        }

        $target = $value;

        return $entry;
    }
}
