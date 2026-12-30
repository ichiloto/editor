<?php

declare(strict_types=1);

namespace Ichiloto\Editor\Database;

use Closure;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandCatalog;
use Ichiloto\Editor\Cutscenes\CutsceneAsset;
use Ichiloto\Editor\Events\CommandMapContext;
use Ichiloto\Editor\Inspector\InputControlType;
use Ichiloto\Engine\Animations\Timelines\BattleBattlerReactionTrack;
use Ichiloto\Engine\Animations\Timelines\BattleMotionAnchor;
use Ichiloto\Engine\Animations\Timelines\BattleMotionSpace;
use Ichiloto\Engine\Animations\Timelines\EffectPresentation;
use Ichiloto\Engine\Animations\Timelines\EffectTrackType;
use Ichiloto\Engine\Animations\Timelines\EffectAnchorLifetime;
use Ichiloto\Engine\Animations\Timelines\EffectCadence;
use Ichiloto\Engine\Animations\Timelines\EffectFacingTarget;
use Ichiloto\Engine\Animations\Timelines\EffectFlightContact;
use Ichiloto\Engine\Animations\Timelines\EffectFlightMode;
use Ichiloto\Engine\Animations\Timelines\EffectFlightRoute;
use Ichiloto\Engine\Animations\Timelines\EffectGroundSpan;
use Ichiloto\Engine\Battle\Presentation\TerminalBattleContacts;
use Ichiloto\Engine\Animations\Timelines\EffectImpactTimingMode;
use Ichiloto\Engine\Animations\Timelines\EffectMotionScope;
use Ichiloto\Engine\Animations\Timelines\EffectStraightFlightFallback;
use Ichiloto\Engine\Animations\Timelines\EffectImageAttachment;
use Ichiloto\Engine\Animations\Timelines\EffectImageDepth;
use Ichiloto\Engine\Animations\Timelines\EffectPoseClock;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImageFit;
use Ichiloto\Engine\Animations\Timelines\EffectTimelineLibrary;
use Ichiloto\Engine\Battle\Presentation\BattleArenaSetting;
use Ichiloto\Engine\Battle\Presentation\BattleContactDirection;
use Ichiloto\Engine\Battle\Presentation\BattleTargetContactSequence;
use Ichiloto\Engine\Cutscenes\Cinematics\CinematicCommandSchema;
use Ichiloto\Engine\Cutscenes\Presentation\CinematicArenaBackdropSource;
use Ichiloto\Engine\Cutscenes\Presentation\CinematicStage;
use Ichiloto\Engine\Events\Interpreter\EventCommandRequirements;
use Ichiloto\Engine\Events\Interpreter\EventScriptContext;
use Ichiloto\Engine\Cutscenes\Summons\SummonEffectTiming;

/**
 * How a cinematic and a summon are edited: the fields, sub-lists and
 * command lists their records offer.
 *
 * Every vocabulary here is the engine's, read from `CinematicCommandSchema`
 * and the interpreter rather than copied: command types, block shapes,
 * subject kinds, camera operations, staged-actor fields, skip policies,
 * finalizer types and shapes, music fields, and the summon definition,
 * timeline and playback fields. The editor adds only labels, controls and
 * which project catalogue a reference is picked from.
 *
 * @package Ichiloto\Editor\Database
 */
final class CutsceneSchemas
{
    /**
     * The Database-style category key of the cinematic records.
     */
    public const string CINEMATICS_KEY = 'cinematics';

    /**
     * The Database-style category key of the summon records.
     */
    public const string SUMMONS_KEY = 'summons';

    /** The effect timeline category the Cutscenes workspace edits. */
    public const string EFFECTS_KEY = 'effects';

    /**
     * The payload key a cinematic's finalizer commands are edited under.
     */
    public const string FINALIZER_KEY = 'finalizer';

    /**
     * The payload key a summon's tracks are edited under.
     */
    public const string TRACKS_KEY = 'tracks';

    /**
     * The payload key a summon's cues are edited under.
     */
    public const string CUES_KEY = 'cues';

    /** The battle effect track that moves the whole battlefield, by the Engine's name for it. */
    public const string FIELD_MOTION_TRACK = EffectTrackType::FIELD_MOTION->value;

    /** The battle effect track that moves the caster or the selected targets, by the Engine's name for it. */
    public const string BATTLER_MOTION_TRACK = EffectTrackType::BATTLER_MOTION->value;
    public const string BATTLER_REACTION_TRACK = EffectTrackType::BATTLER_REACTION->value;

    /** The payload key a summon stage's subjects are edited under. */
    public const string STAGE_SUBJECTS_KEY = 'stage.subjects';

    /** The payload key a summon stage's camera keys are edited under. */
    public const string STAGE_CAMERA_KEY = 'stage.camera';

    /** The payload key a summon stage's cover keys are edited under. */
    public const string STAGE_COVERS_KEY = 'stage.covers';

    /** The payload key a battle stage's arena backdrop keys are edited under. */
    public const string STAGE_ARENA_BACKDROPS_KEY = 'stage.arenaBackdrops';

    /** The lists every stage is edited through, each opened as a frame. */
    private const array STAGE_LISTS = [self::STAGE_SUBJECTS_KEY, self::STAGE_CAMERA_KEY, self::STAGE_COVERS_KEY];

    /** The battle-owned stage key whose tracks take the arena's light. */
    private const string STAGE_ARENA_LIGHTING_KEY = 'stage.arenaLightingTracks';

    public const string RANGE_TIMING_KEYS = 'rangeTiming.keys';

    /** The payload key a timeline's reduced-motion samples are edited under, by the Engine's name for them. */
    public const string REDUCED_MOTION_SAMPLES_KEY = 'reducedMotionSamples';

    /** How a reduced-motion sample that clears the picture reads: its source frame is the Engine's explicit null. */
    public const string REDUCED_MOTION_CLEAR = '(clears the picture)';

    /** How an image track without a default image reads: each of its keyframes names its own. */
    public const string TRACK_IMAGE_NONE = '(none: each keyframe names its image)';

    /** How an image keyframe without an image of its own reads: it shows its track's default image. */
    public const string KEYFRAME_IMAGE_TRACK_DEFAULT = "(the track's default image)";

    /** Where a summon image track is placed: on a battler, the screen, or the graphical stage. */
    public const array SUMMON_IMAGE_ANCHORS = ['target', 'caster', 'screen', 'stage'];

    /**
     * Where a track keeps the tip of a captured ground span, by the names the Engine exports.
     */
    public static function getGroundSpanTipKey(): string
    {
        $contract = EffectGroundSpan::exportContract();

        return $contract['field'] . '.' . $contract['tipField'];
    }

    /** Where a track selects a named attachment on the caster's captured pose cell. */
    public static function getGroundSpanCasterPointKey(): string
    {
        $contract = EffectGroundSpan::exportContract();

        return $contract['field'] . '.' . $contract['casterPointField'];
    }

    private static function getGroundSpanRevealKey(): string
    {
        $contract = EffectGroundSpan::exportContract();

        return $contract['field'] . '.' . $contract['revealField'];
    }

    /** Where a track keeps which way up a captured ground span holds its image, by the names the Engine exports. */
    public static function getGroundSpanOrientationKey(): string
    {
        $contract = EffectGroundSpan::exportContract();

        return $contract['field'] . '.' . $contract['orientationField'];
    }

    /**
     * Returns the cinematic category: one record per asset, its metadata as
     * fields, its cast as a sub-list, and its script and finalizer as
     * command lists opened as frames.
     */
    public static function cinematics(bool $graphical = false, ?ScriptCommandCatalog $commands = null): RecordSchema
    {
        return new RecordSchema(
            key: self::CINEMATICS_KEY,
            entryNoun: 'cinematic',
            storage: RecordStorage::MAP_OWNED,
            relativePath: 'assets/Cutscenes/Cinematics',
            fields: [
                // The id is the folder: identity, not a field to retype.
                new RecordField('id', 'Id', isReadOnly: true),
                new RecordField('name', 'Name'),
                new RecordField('description', 'Description', removeWhenEmpty: true),
                new RecordField('version', 'Version', InputControlType::INTEGER),
                RecordField::reference('startMap', 'Start Map', 'maps', allowsNone: true, noneLabel: '(not declared)'),
                new RecordField('presentation.initial', 'Initial Presentation', options: ['visible', 'hidden', 'black'], removeWhenEmpty: true, displayDefault: 'visible'),
                new RecordField('presentation.reducedMotion', 'Reduced Motion', options: ['final-state'], removeWhenEmpty: true, displayDefault: '(engine default)'),
                ...ConversationFields::getFields(),
                new RecordField('skip.policy', 'Skip Policy', options: CinematicCommandSchema::SKIP_POLICIES),
                new RecordField('checkpoints', 'Checkpoints', codec: RecordFieldCodec::CSV_LIST, removeWhenEmpty: true),
                new RecordField('authoring', 'Authoring Metadata', codec: RecordFieldCodec::KEY_VALUES, removeWhenEmpty: true),
            ],
            labelKey: 'name',
            identityKey: 'id',
            blank: [
                'id' => 'new-cinematic',
                'name' => 'New Cinematic',
                'description' => '',
                'version' => 1,
                'skip' => ['policy' => 'forbidden'],
                'cast' => [],
                CutsceneAsset::COMMANDS_KEY => [],
            ],
            subList: self::castList($graphical),
            commandLists: [
                CutsceneAsset::COMMANDS_KEY => self::cinematicCommandList(CutsceneAsset::COMMANDS_KEY, $graphical,
                    context: EventScriptContext::CINEMATIC, commands: $commands),
                self::FINALIZER_KEY => self::finalizerCommandList(),
            ],
            // The conversation's speakers, addressees and phase groups and the framing subjects, beside the cast.
            subLists: [...ConversationFields::getLists(), ...FramingFields::getLists()],
        );
    }

    /**
     * Returns the summon category: one record per asset, its definition as
     * fields, its tracks and cues as command-style lists opened as frames.
     * The graphical editor also authors what only the graphical presentation
     * reads: each track's motion scope and the timeline's reduced-motion
     * samples.
     */
    public static function summons(bool $graphical = false): RecordSchema
    {
        $fields = [
            new RecordField('id', 'Id', isReadOnly: true),
            new RecordField('name', 'Name'),
            new RecordField('description', 'Description', removeWhenEmpty: true),
            new RecordField('moveName', 'Move Name', removeWhenEmpty: true),
            new RecordField('version', 'Version', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('linkedSummonId', 'Linked Summon Id', removeWhenEmpty: true),
            RecordField::reference('linkedActionId', 'Linked Action', 'skills', allowsNone: true, noneLabel: '(none)'),
            new RecordField('tags', 'Tags', codec: RecordFieldCodec::CSV_LIST, removeWhenEmpty: true),
            // Lore and metadata.
            new RecordField('lore', 'Lore', removeWhenEmpty: true),
            RecordField::reference('element', 'Element', 'elements', allowsNone: true, noneLabel: '(none)'),
            // Elemental affinities share the enemy contract: element to multiplier, read as Assess-style tiers.
            // Omitted means not recorded, which the Summons menu shows as such rather than as "none".
            new RecordField('elementAffinities', 'Element Affinities', removeWhenEmpty: true, codec: RecordFieldCodec::AFFINITIES,
                displayDefault: '(not recorded)'),
            new RecordField('effectiveAgainst', 'Effective Against', codec: RecordFieldCodec::CSV_LIST, reference: 'elements',
                removeWhenEmpty: true, displayDefault: '(not recorded)'),
            // Free-text matchups from before the affinity contract; the Summons menu still shows them.
            new RecordField('strengths', 'Legacy Strengths', codec: RecordFieldCodec::CSV_LIST, removeWhenEmpty: true),
            new RecordField('weaknesses', 'Legacy Weaknesses', codec: RecordFieldCodec::CSV_LIST, removeWhenEmpty: true),
            new RecordField('attributes', 'Attributes', codec: RecordFieldCodec::KEY_VALUES, removeWhenEmpty: true),
            new RecordField('authoring', 'Authoring Metadata', codec: RecordFieldCodec::KEY_VALUES, removeWhenEmpty: true),
            // Availability: omitted is open; declared conditions must hold.
            new RecordField('availability.conditions', 'Availability', codec: RecordFieldCodec::CONDITIONS, removeWhenEmpty: true, displayDefault: '(omitted: open)'),
            // Wielder policy.
            new RecordField('wielders.mode', 'Wielders', options: ['all', 'roles', 'characters'], removeWhenEmpty: true, displayDefault: '(omitted: open)'),
            new RecordField('wielders.roles', 'Wielder Roles', codec: RecordFieldCodec::CSV_LIST, reference: 'classes', removeWhenEmpty: true),
            new RecordField('wielders.characters', 'Wielder Characters', codec: RecordFieldCodec::CSV_LIST, reference: 'actor_ids', removeWhenEmpty: true),
            new RecordField('wielders.tenancy', 'Tenancy', options: ['shared', 'exclusive'], removeWhenEmpty: true, displayDefault: 'shared'),
            // Playback and presentation.
            new RecordField('playback.defaultSpeed', 'Default Speed', InputControlType::FLOAT, removeWhenEmpty: true, displayDefault: '1'),
            RecordField::boolean('playback.allowSkip', 'Allow Skip'),
            RecordField::boolean('playback.loopPreview', 'Loop Preview'),
            new RecordField('transitionIn.type', 'Transition In', options: ['fadeToBlack', 'fadeFromBlack', 'none'], removeWhenEmpty: true, displayDefault: 'fadeToBlack'),
            new RecordField('transitionIn.durationMs', 'Transition In Ms', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '0'),
            new RecordField('transitionIn.color', 'Transition In Color', removeWhenEmpty: true),
            new RecordField('transitionOut.type', 'Transition Out', options: ['fadeFromBlack', 'fadeToBlack', 'none'], removeWhenEmpty: true, displayDefault: 'fadeFromBlack'),
            new RecordField('transitionOut.durationMs', 'Transition Out Ms', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '0'),
            new RecordField('transitionOut.color', 'Transition Out Color', removeWhenEmpty: true),
            new RecordField('effectTiming.mode', 'Effect Timing', options: SummonEffectTiming::AUTHORING_MODES, removeWhenEmpty: true, displayDefault: SummonEffectTiming::DEFAULT_MODE),
            RecordField::reference('effectTiming.cueId', 'Effect Cue', 'summon_cues', allowsNone: true, noneLabel: '(none)'),
            new RecordField('effectTiming.frame', 'Effect Frame', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('targetPresentation.mode', 'Target Presentation', options: ['full_screen', 'inline'], removeWhenEmpty: true, displayDefault: 'full_screen'),
            RecordField::boolean('targetPresentation.showCasterNameBanner', 'Caster Name Banner'),
            // Timeline.
            new RecordField('formatVersion', 'Timeline Format', InputControlType::INTEGER),
            new RecordField('fps', 'FPS', InputControlType::INTEGER),
            new RecordField('lengthFrames', 'Length (frames)', InputControlType::INTEGER),
            new RecordField('restFrame', 'Rest Frame', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: 'Last frame'),
            new RecordField('editor', 'Editor Metadata', codec: RecordFieldCodec::KEY_VALUES, removeWhenEmpty: true),
        ];

        return new RecordSchema(
            key: self::SUMMONS_KEY,
            entryNoun: 'summon',
            storage: RecordStorage::MAP_OWNED,
            relativePath: 'assets/Cutscenes/Summons',
            fields: $fields,
            labelKey: 'name',
            identityKey: 'id',
            blank: [
                'id' => 'new-summon',
                'name' => 'New Summon',
                'description' => '',
                'formatVersion' => 1,
                'fps' => 12,
                'lengthFrames' => 24,
                self::TRACKS_KEY => [],
                self::CUES_KEY => [],
            ],
            commandLists: [
                self::TRACKS_KEY => self::trackList($graphical),
                self::CUES_KEY => self::cueList(),
                self::STAGE_SUBJECTS_KEY => self::stageSubjectList(),
                self::STAGE_CAMERA_KEY => self::stageCameraList(),
                self::STAGE_COVERS_KEY => self::stageCoverList(),
                self::STAGE_ARENA_BACKDROPS_KEY => self::stageArenaBackdropList(),
                ...($graphical ? [self::REDUCED_MOTION_SAMPLES_KEY => self::reducedMotionSampleList()] : []),
            ],
            // A sequence with a stage edits it as rows and lists of its own.
            // A summon plays in battle, so its stage always offers the arena's backdrops and light.
            fieldsFor: static fn(array $payload): array => is_array($payload['stage'] ?? null)
                ? [...$fields, ...self::stageFields(), self::stageArenaLightingField()] : $fields,
            commandListsFor: static fn(array $payload): array => [
                self::TRACKS_KEY, self::CUES_KEY,
                ...(is_array($payload['stage'] ?? null) ? [...self::STAGE_LISTS, self::STAGE_ARENA_BACKDROPS_KEY] : []),
                ...($graphical && self::offersReducedMotionSamples($payload) ? [self::REDUCED_MOTION_SAMPLES_KEY] : []),
            ],
        );
    }

    /**
     * Whether a timeline's reduced-motion samples are authored in the sequence being edited. The Engine
     * selects held drawings for the graphical presentation alone, so of a timeline with separate terminal
     * and graphical sequences the plan belongs in the graphical one; a terminal sequence that already holds
     * one still lists it.
     *
     * @param array<string, mixed> $payload The record as it is edited.
     */
    private static function offersReducedMotionSamples(array $payload): bool
    {
        return ($payload[CutsceneAsset::SEQUENCE_KEY] ?? null) !== EffectPresentation::TERMINAL->value
            || array_key_exists(self::REDUCED_MOTION_SAMPLES_KEY, $payload);
    }

    /**
     * A fixed, once-playing timeline's reduced-motion samples, as the Engine's `EffectReducedMotionSamples`
     * reads them: from frame zero to the timeline's last frame, one after another, each holding the drawing
     * of an authored frame for its duration, or clearing the picture. The Engine judges their order and
     * cover on save. A list emptied of its last sample goes from the file: the Engine reads none as the
     * timeline's rest frame, and refuses an empty list.
     *
     * A sample that clears holds an explicit `null` source frame, never a missing key. The source frame's
     * row reads {@see REDUCED_MOTION_CLEAR} for it; that label, or an empty value, written to the row keeps
     * the key with `null`, and a number holds that frame, zero included.
     */
    public static function reducedMotionSampleList(): RecordSubList
    {
        return new RecordSubList(
            key: self::REDUCED_MOTION_SAMPLES_KEY,
            prefix: 'reducedSample',
            singular: 'reduced-motion sample',
            fields: [
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('duration', 'Duration', InputControlType::INTEGER),
                // Removed when cleared, as the row machinery clears any field, and put back as null below.
                new RecordField('sourceFrame', 'Source Frame', InputControlType::INTEGER, removeWhenEmpty: true,
                    displayDefault: self::REDUCED_MOTION_CLEAR),
            ],
            blank: ['frame' => 0, 'duration' => 1, 'sourceFrame' => 0],
            heading: 'Reduced Motion Samples',
            removeWhenEmpty: true,
            prepareEdit: static function (array $entry, string $field): array {
                if ($field === 'sourceFrame' && ! array_key_exists('sourceFrame', $entry)) {
                    $entry['sourceFrame'] = null;
                }

                return $entry;
            },
        );
    }

    /**
     * Which motion setting draws a track, as the Engine's `EffectMotionScope` names them: every one, or
     * only normal or only reduced motion. A track that names none is drawn in every one, and stays
     * without the key; the empty choice removes it. The Engine draws a motion-specific track in the
     * graphical presentation alone and judges the rest on save.
     */
    private static function trackMotionField(): RecordField
    {
        return new RecordField('motion', 'Motion', options: ['', ...array_column(EffectMotionScope::cases(), 'value')],
            removeWhenEmpty: true, displayDefault: EffectMotionScope::ALL->value);
    }

    /**
     * A summon's graphical stage: its own canvas in stage units, the frames
     * it is shown from and until the arena returns, and what it is drawn on.
     * Its subjects, camera and cover keys are lists opened as frames. A stage
     * battle plays also has {@see stageArenaLightingField()} and
     * {@see stageArenaBackdropList()}.
     *
     * @return list<RecordField>
     */
    public static function stageFields(): array
    {
        return [
            new RecordField('stage.canvas', 'Stage Canvas', codec: RecordFieldCodec::SIZE),
            new RecordField('stage.startFrame', 'Stage Start Frame', InputControlType::INTEGER),
            new RecordField('stage.restoreFrame', 'Stage Restore Frame', InputControlType::INTEGER),
            // The still shown during the stage in reduced motion; absent, the sequence's rest frame serves.
            new RecordField('stage.restFrame', 'Stage Rest Frame', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: 'Sequence rest frame'),
            // black, white or #RRGGBB, as cover colours are written.
            new RecordField('stage.background', 'Stage Background', removeWhenEmpty: true, displayDefault: 'black'),
        ];
    }

    /** A battle stage's image tracks that take the resolved arena's scene light; self-lit art is left out. */
    public static function stageArenaLightingField(): RecordField
    {
        return new RecordField(self::STAGE_ARENA_LIGHTING_KEY, 'Stage Arena Lighting Tracks', codec: RecordFieldCodec::CSV_LIST,
            removeWhenEmpty: true, reference: ReferenceCatalog::STAGE_IMAGE_TRACKS);
    }

    /**
     * Whether an effect's stage offers a battle-owned key: when battle plays the stage, by the rule given, or when the
     * stage holds the key, so data a standalone stage refuses can be seen and removed.
     *
     * @param string $stageKey The key within the stage (`arenaBackdrops`).
     * @param (Closure(string): bool)|null $playsStageInBattle Whether battle plays the stage of the effect of an id.
     */
    private static function offersArenaStageKey(array $payload, string $stageKey, ?Closure $playsStageInBattle): bool
    {
        $stage = $payload['stage'] ?? null;

        return is_array($stage) && (array_key_exists($stageKey, $stage)
            || ($playsStageInBattle !== null && is_string($payload[CutsceneAsset::ORIGIN_KEY] ?? null)
                && $playsStageInBattle($payload[CutsceneAsset::ORIGIN_KEY])));
    }

    /**
     * The subjects a stage places art on: each a stable id, where it stands,
     * its registered box and the point of that box that stands there, and
     * named points within the box (a chest, the ground) that art and effects
     * attach to.
     */
    public static function stageSubjectList(): RecordSubList
    {
        return new RecordSubList(
            key: self::STAGE_SUBJECTS_KEY,
            prefix: 'subject',
            singular: 'subject',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('position', 'Position', codec: RecordFieldCodec::COORDINATES),
                new RecordField('size', 'Size', codec: RecordFieldCodec::SIZE),
                new RecordField('pivot', 'Pivot', codec: RecordFieldCodec::NORMALIZED_POINT, removeWhenEmpty: true, displayDefault: '0.5, 1 (bottom centre)'),
            ],
            blank: ['id' => 'subject', 'position' => ['x' => 0, 'y' => 0], 'size' => ['width' => 100, 'height' => 100]],
            nestedLists: ['*' => self::stageAttachmentList()],
            heading: 'Stage Subjects',
            removeWhenEmpty: true,
        );
    }

    /**
     * A stage subject's named points: each from 0 to 1 across and down its
     * registered box.
     */
    public static function stageAttachmentList(): RecordSubList
    {
        return new RecordSubList(
            key: 'attachments',
            prefix: 'attachment',
            singular: 'point',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('x', 'X', InputControlType::FLOAT),
                new RecordField('y', 'Y', InputControlType::FLOAT),
            ],
            blank: ['id' => 'point', 'x' => 0.5, 'y' => 0.5],
            removeWhenEmpty: true,
        );
    }

    /**
     * The stage camera's keys, in frame order from frame zero: the stage
     * point at the centre of the view and how near it is.
     */
    public static function stageCameraList(): RecordSubList
    {
        return new RecordSubList(
            key: self::STAGE_CAMERA_KEY,
            prefix: 'camera',
            singular: 'camera key',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('focus', 'Focus', codec: RecordFieldCodec::COORDINATES),
                new RecordField('zoom', 'Zoom', InputControlType::FLOAT),
                new RecordField('easing', 'Easing', options: ['', ...CinematicStage::EASINGS], removeWhenEmpty: true, displayDefault: '(linear)'),
            ],
            blank: ['id' => 'key', 'frame' => 0, 'focus' => ['x' => 0, 'y' => 0], 'zoom' => 1],
            heading: 'Stage Camera',
        );
    }

    /**
     * The stage's full-screen covers, in frame order: a colour and how
     * opaque it is, from frame zero to a clear last frame.
     */
    public static function stageCoverList(): RecordSubList
    {
        return new RecordSubList(
            key: self::STAGE_COVERS_KEY,
            prefix: 'cover',
            singular: 'cover key',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('color', 'Color'),
                new RecordField('opacity', 'Opacity', InputControlType::FLOAT),
                new RecordField('easing', 'Easing', options: ['', ...CinematicStage::EASINGS], removeWhenEmpty: true, displayDefault: '(linear)'),
            ],
            blank: ['id' => 'cover', 'frame' => 0, 'color' => 'black', 'opacity' => 1],
            heading: 'Stage Covers',
            removeWhenEmpty: true,
        );
    }

    /**
     * A battle stage's backdrop keys, in frame order from the stage's start
     * frame: each holds until the next key or the restore frame, and draws
     * the battle's resolved arena, or the artwork its arena's setting
     * (outdoor, indoor or underground) chooses.
     */
    public static function stageArenaBackdropList(): RecordSubList
    {
        $assets = array_map(static fn(BattleArenaSetting $setting): RecordField => RecordField::reference('assets.' . $setting->value,
            ucfirst($setting->value) . ' Image', 'png_assets', allowsNone: true, noneLabel: '(none)'), BattleArenaSetting::cases());

        return new RecordSubList(
            key: self::STAGE_ARENA_BACKDROPS_KEY,
            prefix: 'backdrop',
            singular: 'backdrop key',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('source', 'Source', options: array_column(CinematicArenaBackdropSource::cases(), 'value')),
            ],
            blank: ['id' => 'backdrop', 'frame' => 0, 'source' => CinematicArenaBackdropSource::ARENA->value],
            // A setting key draws its artwork; an arena key draws the arena itself, so it reads none.
            variants: [CinematicArenaBackdropSource::ARENA->value => [], CinematicArenaBackdropSource::SETTING->value => $assets],
            variantKey: 'source',
            heading: 'Stage Arena Backdrops',
            removeWhenEmpty: true,
            orderField: 'frame',
            // Clearing a key's last image leaves no empty map behind.
            prepareEdit: static function (array $entry): array {
                if (($entry['assets'] ?? null) === []) { unset($entry['assets']); }

                return $entry;
            },
            // The first key opens the stage; each later one starts after the last, under an id of its own.
            blankFor: static function (array $record): array {
                $keys = is_array($record['stage']['arenaBackdrops'] ?? null) ? array_values($record['stage']['arenaBackdrops']) : [];
                $last = $keys === [] ? null : $keys[array_key_last($keys)];
                $ids = array_column(array_filter($keys, is_array(...)), 'id');
                $id = 'backdrop';
                for ($number = 2; in_array($id, $ids, true); $number++) { $id = 'backdrop-' . $number; }

                return ['id' => $id, 'frame' => is_array($last) && is_int($last['frame'] ?? null) ? $last['frame'] + 1
                    : (is_int($record['stage']['startFrame'] ?? null) ? $record['stage']['startFrame'] : 0),
                    'source' => CinematicArenaBackdropSource::ARENA->value];
            },
        );
    }

    /**
     * Returns the cast sub-list: who a cinematic addresses.
     */
    public static function castList(bool $graphical = false): RecordSubList
    {
        return new RecordSubList(
            key: 'cast',
            prefix: 'cast',
            singular: 'cast member',
            fields: [
                new RecordField('kind', 'Kind', options: ['player', 'party_actor', 'npc', 'staged_actor', ...($graphical ? ['world_object'] : [])],
                    displayDefault: 'staged_actor'),
            ],
            blank: ['kind' => 'staged_actor', 'id' => 'actor', 'sprite' => ['@'], 'x' => 0, 'y' => 0],
            variants: [
                'player' => [new RecordField('id', 'Id')],
                'party_actor' => [RecordField::reference('id', 'Actor', 'actors')],
                'npc' => [new RecordField('id', 'NPC Id', reference: 'map_npcs')],
                'world_object' => [RecordField::reference('id', 'World Object', 'map_world_objects')],
                'staged_actor' => static fn(array $entry): array => self::stagedActorFields($graphical, $entry),
            ],
            variantKey: 'kind',
            nestedLists: $graphical ? ['staged_actor' => StagedActorFields::getSuppressionList(...)] : [],
            // The Engine stages a cast member that names no kind.
            variantDefault: 'staged_actor',
            prepareEdit: static fn(array $entry, string $field): array => StagedActorFields::preparePlaneEdit(StagedActorFields::preparePositionEdit(
                StagedActorFields::prepareAppearanceEdit($graphical ? StagedActorFields::prepareEdit($entry, $field) : $entry, $field), $field), $field),
        );
    }

    /**
     * Returns the fields a staged actor declares: the engine's
     * `STAGED_ACTOR_FIELDS`, each with a control.
     *
     * @return RecordField[]
     */
    public static function stagedActorFields(bool $graphical = false, array $entry = []): array
    {
        $axes = [new RecordField('x', 'X', InputControlType::INTEGER), new RecordField('y', 'Y', InputControlType::INTEGER)];
        // A visual bound to a real subject inherits its position: it is never placed relative to another subject,
        // and the graphical editor that binds it offers no coordinates either.
        $position = match (true) {
            ! isset($entry['subject']) => RelativePositionFields::getFields($entry, $axes, cinematic: true, graphical: $graphical, attachable: true),
            $graphical => [],
            default => $axes,
        };
        $fields = [
            new RecordField('id', 'Id'),
            new RecordField('sprite', 'Sprite', InputControlType::MULTILINE, codec: RecordFieldCodec::LINES, removeWhenEmpty: true),
            new RecordField('asset', 'Asset', removeWhenEmpty: true),
            ...$position,
            // An independent replacement that names no facing keeps the visual's current heading in the Engine.
            ...EndFacingFields::getFields($entry, cinematic: true, graphical: $graphical,
                facingDefault: ($entry['replace'] ?? false) === true && ! isset($entry['subject']) ? '(keep current facing)' : 'south'),
            RecordField::boolean('visible', 'Visible', removeWhenEmpty: false, displayDefault: 'true'),
            RecordField::boolean('collision', 'Collision'),
            self::getFieldPlaneField(),
            new RecordField('sprites.north', 'Sprite North', InputControlType::MULTILINE, codec: RecordFieldCodec::LINES, removeWhenEmpty: true),
            new RecordField('sprites.south', 'Sprite South', InputControlType::MULTILINE, codec: RecordFieldCodec::LINES, removeWhenEmpty: true),
            new RecordField('sprites.east', 'Sprite East', InputControlType::MULTILINE, codec: RecordFieldCodec::LINES, removeWhenEmpty: true),
            new RecordField('sprites.west', 'Sprite West', InputControlType::MULTILINE, codec: RecordFieldCodec::LINES, removeWhenEmpty: true),
        ];

        // A map NPC's look replaces the actor's own glyphs and sheet; a bound visual already wears its subject's.
        if (! isset($entry['subject'])) {
            $look = [new RecordField('appearance.kind', 'Look Of', options: ['', ...CinematicCommandSchema::STAGED_ACTOR_APPEARANCE_KINDS],
                removeWhenEmpty: true, displayDefault: '(its own look)')];
            if (($entry['appearance']['kind'] ?? null) === 'npc') {
                $look[] = RecordField::reference('appearance.id', 'Look Of NPC', 'map_npcs');
            }
            array_splice($fields, 1, 0, $look);
        }
        if (isset($entry['appearance'])) {
            $fields = array_values(array_filter($fields, static fn(RecordField $field): bool
                => $field->key !== 'sprite' && $field->key !== 'asset' && ! str_starts_with($field->key, 'sprites.')));
        }

        if (! $graphical) {
            return $fields;
        }

        if (isset($entry['subject'])) {
            $fields = array_values(array_filter($fields, static fn(RecordField $field): bool
                => ! in_array($field->key, [EndFacingFields::FACING_FIELD, EndFacingFields::KIND_FIELD, EndFacingFields::ID_FIELD,
                    'collision'], true)));
        }

        return [...$fields, ...StagedActorFields::getFields($entry)];
    }

    /**
     * Where a `field_animation` effect or a staged actor's graphical art draws, as the Engine's cinematic schema
     * exports the choice (`fieldPlane`): its field, values and default are the Engine's. The plane is graphical
     * presentation only; Terminal glyphs, placement, collision and saves are the same on either.
     */
    public static function getFieldPlaneField(): RecordField
    {
        $plane = CinematicCommandSchema::export()['fieldPlane'];

        return new RecordField($plane['field'], 'Draw Plane', options: $plane['options'], removeWhenEmpty: true,
            displayDefault: $plane['default']);
    }

    /**
     * Returns the command list a cinematic script is edited as: every type
     * the interpreter understands, each with its fields, nested blocks as
     * frames, and routes, lanes and camera points as nested lists.
     *
     * @param EventScriptContext $context Where the Engine runs the list: a cinematic's own script, whose text lines
     *   select the speakers and addressees its conversation binds and whose framing phases select the subjects it
     *   binds, or a reusable script awaiting its caller, which cannot know which cinematic runs it. The list offers
     *   the built-in types the Engine says are available there ({@see EventCommandRequirements::isAvailable()}).
     */
    public static function cinematicCommandList(string $key, bool $graphical = false, array $blank = ['type' => 'wait', 'seconds' => 0.5],
        EventScriptContext $context = EventScriptContext::REUSABLE, ?ScriptCommandCatalog $commands = null): RecordSubList
    {
        $ownScript = $context === EventScriptContext::CINEMATIC;

        return new RecordSubList(
            key: $key,
            prefix: 'command',
            singular: 'command',
            fields: [
                new RecordField('type', 'Type', options: [
                    ...array_values(array_filter(CinematicCommandSchema::COMMAND_TYPES,
                        static fn(string $type): bool => EventCommandRequirements::isAvailable($type, $context))),
                    ...RecordSchemaCatalog::getRegisteredCommandTypes(commands: $commands),
                ]),
            ],
            blank: $blank,
            variants: self::cinematicCommandVariants($graphical, $ownScript, $commands),
            variantKey: 'type',
            nestedLists: [
                'move_route' => static fn(array $entry): ?RecordSubList => MovementRouteFields::getPointList($entry, cinematic: true, graphical: $graphical),
                'parallel' => self::laneList(),
                FramingFields::getCommandType() => FramingFields::getSelectionList($ownScript),
                'camera' => static fn(array $entry): ?RecordSubList => strtolower(strval($entry['operation'] ?? '')) === 'route' ? self::cameraPointList($graphical) : null,
                ...RecordSchemaCatalog::getRegisteredCommandLists($graphical, $commands),
                ...($graphical ? ['stage_actor' => StagedActorFields::getSuppressionList(...)] : []),
            ],
            variantArms: [
                ...self::getBlockArms(),
                'choice' => ['cancel' => 'Cancel'],
                ...StorybookPlaybackFields::getCommandArms(),
            ],
            // A block of this script holds this script's commands: a reusable script's blocks its staging vocabulary.
            isCommandList: true,
            exclusiveFields: [['effect', 'animation'], ['effect', 'id'], ['effect', 'secondsPerFrame']],
            prepareEdit: static function (array $entry, string $field) use ($graphical, $commands): array {
                $entry = InnPresentationFields::prepareEdit($entry, $field, $commands);
                $entry = $graphical ? StagedActorFields::prepareEdit($entry, $field) : $entry;
                $entry = StagedActorFields::prepareAppearanceEdit($entry, $field);
                $entry = StagedActorFields::preparePositionEdit($entry, $field);
                $entry = StagedActorFields::preparePlaneEdit($entry, $field);
                return MovementRouteFields::prepareEdit($entry, $field);
            },
        );
    }

    /**
     * The command lists the Engine's blocks run in order, as arms opened as frames: a `sequence`'s and a `framing`
     * phase's commands, by the Engine's nested block shapes ({@see CommandMapContext::getBodyKeys()}).
     *
     * @return array<string, array<string, string>> Block type => (body key => label).
     */
    private static function getBlockArms(): array
    {
        $arms = [];
        foreach (CinematicCommandSchema::BLOCK_TYPES as $type) {
            foreach (CommandMapContext::getBodyKeys($type) as $key) {
                $arms[$type][$key] = ucfirst($type);
            }
        }

        return $arms;
    }

    /**
     * Returns the finalizer command list: only the types the engine allows
     * a finalizer to hold, each in the exact shape the engine requires.
     */
    public static function finalizerCommandList(): RecordSubList
    {
        $variants = self::cinematicCommandVariants();

        return new RecordSubList(
            key: self::FINALIZER_KEY,
            prefix: 'final',
            singular: 'finalizer command',
            fields: [
                new RecordField('type', 'Type', options: CinematicCommandSchema::FINALIZER_COMMAND_TYPES),
            ],
            blank: ['type' => 'set_switch', 'name' => 'cinematic_complete', 'value' => true],
            variants: [
                'set_switch' => $variants['set_switch'],
                'set_variable' => [
                    new RecordField('name', 'Variable'),
                    new RecordField('value', 'Value'),
                ],
                'record_event' => $variants['record_event'],
                'move_player' => $variants['move_player'],
                'transfer' => $variants['transfer'],
                \Ichiloto\Engine\Field\MapDoorReference::COMMAND => RecordSchemaCatalog::getDoorTransferFields(),
                'camera' => [
                    new RecordField('operation', 'Operation', options: ['attach', 'reset']),
                ],
                'remove_actor' => [new RecordField('actorId', 'Actor', reference: 'cinematic_cast')],
                'clear_presentation' => [],
                'cinematic_music' => [
                    RecordField::reference('track', 'Track', 'bgm'),
                    RecordField::boolean('loop', 'Loop', removeWhenEmpty: false),
                    new RecordField('completionBehavior', 'On Completion', options: CinematicCommandSchema::MUSIC_COMPLETION_BEHAVIORS),
                    new RecordField('fadeIn', 'Fade In (s)', InputControlType::FLOAT, removeWhenEmpty: true),
                    new RecordField('fadeOut', 'Fade Out (s)', InputControlType::FLOAT, removeWhenEmpty: true),
                ],
            ],
            variantKey: 'type',
        );
    }

    /**
     * Returns the per-type fields of cinematic commands: the interpreter's
     * base vocabulary extended with the cinematic families.
     *
     * @return array<string, RecordField[]|\Closure(array<string, mixed>): RecordField[]>
     */
    public static function cinematicCommandVariants(bool $graphical = false, bool $ownScript = false,
        ?ScriptCommandCatalog $commands = null): array
    {
        $base = RecordSchemaCatalog::eventCommandVariants($graphical, $commands);
        if ($ownScript) {
            $base['text'] = [...$base['text'], ...ConversationFields::getLineFields()];
        }
        $subject = static fn(string $prefix, string $label, bool $screen = false, array $entry = []): array => [
            new RecordField(
                $prefix . '.kind',
                $label . ' Kind',
                options: $screen
                    ? array_values(array_diff(CinematicCommandSchema::SUBJECT_KINDS, $graphical ? [] : ['world_object']))
                    : array_values(array_diff(CinematicCommandSchema::SUBJECT_KINDS, $graphical ? ['screen_position'] : ['screen_position', 'world_object'])),
            ),
            new RecordField($prefix . '.id', $label . ' Id', reference: ($entry[$prefix]['kind'] ?? null) === 'world_object' ? 'map_world_objects' : 'cinematic_subjects', removeWhenEmpty: true, allowsNone: true),
            new RecordField($prefix . '.x', $label . ' X', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField($prefix . '.y', $label . ' Y', InputControlType::INTEGER, removeWhenEmpty: true),
        ];

        $timedText = CinematicCommandSchema::export()['timedTextPresentation'];
        $timedTextFields = [
            new RecordField('title', 'Title', removeWhenEmpty: true),
            new RecordField('text', 'Text', InputControlType::MULTILINE, removeWhenEmpty: true),
            new RecordField('seconds', 'Seconds', InputControlType::FLOAT, removeWhenEmpty: true, displayDefault: '2.5'),
            new RecordField($timedText['field'], 'Display On', options: $timedText['options'],
                removeWhenEmpty: true, displayDefault: $timedText['default']),
        ];

        return [
            ...$base,
            'move_route' => static fn(array $entry): array => MovementRouteFields::getFields($entry, cinematic: true),
            'transfer' => [
                RecordField::reference('map', 'Map', 'maps'),
                new RecordField('x', 'X', InputControlType::INTEGER),
                new RecordField('y', 'Y', InputControlType::INTEGER),
                new RecordField('sprite', 'Player Sprite', InputControlType::MULTILINE, codec: RecordFieldCodec::LINES, removeWhenEmpty: true),
            ],
            \Ichiloto\Engine\Field\MapDoorReference::COMMAND => RecordSchemaCatalog::getDoorTransferFields(),
            'sequence' => [],
            'parallel' => [],
            // A framing phase is its required subjects, a nested list, and its body, a frame.
            FramingFields::getCommandType() => [],
            'common_event' => [RecordField::reference('id', 'Common Event', 'common_events')],
            'checkpoint' => [new RecordField('name', 'Checkpoint', reference: 'cinematic_checkpoints')],
            'camera' => static fn(array $entry): array => [
                new RecordField('operation', 'Operation', options: CinematicCommandSchema::CAMERA_OPERATIONS),
                ...(in_array($entry['operation'] ?? '', ['focus', 'pan', 'track'], true) ? $subject('target', 'Target', entry: $entry) : []),
                ...(in_array($entry['operation'] ?? '', ['pan', 'track', 'shake'], true)
                    ? [new RecordField('seconds', 'Seconds', InputControlType::FLOAT)]
                    : []),
                ...(($entry['operation'] ?? '') === 'shake'
                    ? [new RecordField('magnitude', 'Magnitude', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '1')]
                    : []),
            ],
            'stage_actor' => static fn(array $entry): array => $graphical
                ? StagedActorFields::getCommandFields($entry)
                : self::stagedActorFields(entry: $entry),
            'show_actor' => [new RecordField('actorId', 'Actor', reference: 'cinematic_cast')],
            'hide_actor' => [new RecordField('actorId', 'Actor', reference: 'cinematic_cast')],
            'remove_actor' => [new RecordField('actorId', 'Actor', reference: 'cinematic_cast')],
            // An effect timeline owns its frame rate, so a command names
            // either an effect or a legacy animation and its pace, never
            // both; choosing one removes the other (see exclusiveFields).
            'field_animation' => static fn(array $entry): array => array_key_exists('effect', $entry)
                ? [
                    new RecordField('effect', 'Effect', reference: 'effects', removeWhenEmpty: true, allowsNone: true, displayDefault: '(legacy animation)'),
                    ...$subject('target', 'Target', true, $entry),
                    self::getFieldPlaneField(),
                ]
                : [
                    new RecordField('effect', 'Effect', reference: 'effects', removeWhenEmpty: true, allowsNone: true, displayDefault: '(legacy animation)'),
                    RecordField::reference('animation', 'Animation', 'animations'),
                    ...$subject('target', 'Target', true, $entry),
                    new RecordField('secondsPerFrame', 'Seconds Per Frame', InputControlType::FLOAT, removeWhenEmpty: true, displayDefault: '0.12'),
                    self::getFieldPlaneField(),
                ],
            ...array_fill_keys($timedText['commands'], $timedTextFields),
            'transition' => [
                new RecordField('style', 'Style', options: ['fade', 'wipe', 'none'], removeWhenEmpty: true, displayDefault: 'fade'),
                new RecordField('direction', 'Direction', options: ['out', 'in']),
                new RecordField('seconds', 'Seconds', InputControlType::FLOAT, removeWhenEmpty: true, displayDefault: '0.24'),
            ],
            'clear_presentation' => [],
            'cinematic_music' => [
                RecordField::reference('track', 'Track', 'bgm'),
                RecordField::boolean('loop', 'Loop', removeWhenEmpty: false),
                new RecordField('fadeIn', 'Fade In (s)', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('fadeOut', 'Fade Out (s)', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('completionBehavior', 'On Completion', options: CinematicCommandSchema::MUSIC_COMPLETION_BEHAVIORS, removeWhenEmpty: true, displayDefault: 'continue'),
            ],
        ];
    }

    /**
     * Returns the lane list of a parallel block: stable lane ids, each lane
     * owning its command list as a frame.
     */
    public static function laneList(): RecordSubList
    {
        return new RecordSubList(
            key: 'lanes',
            prefix: 'lane',
            singular: 'lane',
            fields: [new RecordField('id', 'Id')],
            blank: ['id' => 'lane', 'commands' => [['type' => 'wait', 'seconds' => 0.5]]],
            commandArms: ['commands' => 'Lane'],
        );
    }

    /**
     * Returns the points of a camera route: a target each, with a duration.
     */
    public static function cameraPointList(bool $graphical = false): RecordSubList
    {
        return new RecordSubList(
            key: 'points',
            prefix: 'point',
            singular: 'route point',
            fields: [],
            getFields: static fn(array $entry): array => [
                new RecordField('kind', 'Kind', options: array_values(array_diff(CinematicCommandSchema::SUBJECT_KINDS, $graphical ? ['screen_position'] : ['screen_position', 'world_object']))),
                new RecordField('id', 'Id', reference: ($entry['kind'] ?? null) === 'world_object' ? 'map_world_objects' : 'cinematic_subjects', removeWhenEmpty: true, allowsNone: true),
                new RecordField('x', 'X', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('y', 'Y', InputControlType::INTEGER, removeWhenEmpty: true),
                new RecordField('seconds', 'Seconds', InputControlType::FLOAT),
            ],
            blank: ['kind' => 'position', 'x' => 0, 'y' => 0, 'seconds' => 0.5],
        );
    }

    /**
     * Returns the effect timeline category: one record per effect, the
     * sequence being edited as fields, its tracks and cues as lists opened
     * as frames. Every row is a key the Engine's effect library reads; an
     * effect with separate terminal and graphical sequences is edited one
     * sequence at a time. Battle-only keys (impact timing, facing, image
     * attachment, flips, flash and shake) are offered for every
     * effect; validation says where
     * an effect is used that refuses them.
     */
    /**
     * @param (Closure(string): bool)|null $playsStageInBattle Whether battle plays the stage of the effect of an id, so
     *     it offers the arena's backdrops and light; without it, an effect's stage offers only those it holds.
     */
    public static function effects(bool $graphical = false, ?Closure $playsStageInBattle = null): RecordSchema
    {
        $contactField = TerminalBattleContacts::FIELD;
        $intervalField = $contactField . '.intervalFrames';
        $captureField = EffectGroundSpan::exportContract()['captureField'];
        $graphicalContact = BattleTargetContactSequence::FIELD;
        $directionField = $graphicalContact . '.direction';
        $staggerField = $graphicalContact . '.intervalFrames';
        $resultField = $graphicalContact . '.' . BattleTargetContactSequence::RESULT_FIELD;
        $previewField = $graphicalContact . '.' . BattleTargetContactSequence::PREVIEW_REACTION_FIELD;
        $graphicalContactFields = [
            new RecordField($directionField, 'Contact Sweep Direction',
                options: ['', ...array_column(BattleContactDirection::cases(), 'value')],
                removeWhenEmpty: true, displayDefault: '(off)'),
            new RecordField($staggerField, 'Contact Stagger (frames)', InputControlType::INTEGER,
                removeWhenEmpty: true, displayDefault: '(off)'),
            new RecordField($graphicalContact . '.firstFrame', 'First Contact Frame', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField($graphicalContact . '.lastFrame', 'Last Contact Frame', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField($resultField, 'Show Results at Contact',
                InputControlType::BOOLEAN, removeWhenEmpty: true, displayDefault: 'false'),
            new RecordField($graphicalContact . '.tracks', 'Graphical Contact Tracks', codec: RecordFieldCodec::CSV_LIST,
                removeWhenEmpty: true, reference: ReferenceCatalog::EFFECT_GRAPHICAL_CONTACT_TRACKS),
        ];
        $terminalFields = [
            new RecordField($captureField, 'Target Capture Frame', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '(omitted)'),
            new RecordField($intervalField, 'Contact Spacing (frames)', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '(off)'),
            new RecordField($contactField . '.tracks', 'Contact Tracks', codec: RecordFieldCodec::CSV_LIST,
                removeWhenEmpty: true, reference: ReferenceCatalog::EFFECT_TERMINAL_CONTACT_TRACKS),
        ];
        $fields = [
            new RecordField('id', 'Id', isReadOnly: true),
            new RecordField('fps', 'FPS', InputControlType::INTEGER),
            new RecordField('lengthFrames', 'Length (frames)', InputControlType::INTEGER),
            new RecordField('playback', 'Playback', options: ['once', 'loop'], removeWhenEmpty: true, displayDefault: 'once'),
            new RecordField('loopFrom', 'Loop From', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '0'),
            new RecordField('restFrame', 'Rest Frame', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '0'),
            // Battle only: fixed plays at its FPS; battle_phase spreads its frames
            // over the battle phase it plays in, as the battle's pace sets it.
            new RecordField(
                'cadence',
                'Cadence',
                options: array_map(static fn(EffectCadence $cadence): string => $cadence->value, EffectCadence::cases()),
                removeWhenEmpty: true,
                displayDefault: EffectCadence::FIXED->value,
            ),
            // Battle only: when the command's result lands.
            // Arena resolves at its frame on the restored battlefield, after a staged target effect's restore frame.
            new RecordField('effectTiming.mode', 'Impact Timing', options: array_column(EffectImpactTimingMode::cases(), 'value'),
                removeWhenEmpty: true, displayDefault: '(omitted)'),
            new RecordField('effectTiming.frame', 'Impact Frame', InputControlType::INTEGER, removeWhenEmpty: true),
            RecordField::reference('effectTiming.cueId', 'Impact Cue', 'effect_cues', allowsNone: true, noneLabel: '(none)'),
            ...($graphical ? [
                new RecordField('poseSyncFrame', 'Pose Sync Frame', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '(omitted)'),
                // Battle only: the frame the selected targets and the caster's ground are captured on, once, for
                // the ground images that keep that placement. Frame 0 is a frame of its own, never an omission.
                new RecordField(EffectGroundSpan::exportContract()['captureField'], 'Target Capture Frame', InputControlType::INTEGER,
                    removeWhenEmpty: true, displayDefault: '(omitted)'),
                new RecordField('poseClock', 'Pose Clock',
                    options: ['', ...array_map(static fn(EffectPoseClock $clock): string => $clock->value, EffectPoseClock::cases())],
                    removeWhenEmpty: true, displayDefault: EffectPoseClock::ANNOUNCEMENT->value),
                new RecordField('rangeTiming.minDistance', 'Far Range Threshold', InputControlType::FLOAT, removeWhenEmpty: true),
                RecordField::reference('flightTiming.track', 'Flight Track', ReferenceCatalog::EFFECT_FLIGHT_TRACKS,
                    allowsNone: true, noneLabel: '(none)'),
                new RecordField('flightTiming.speed', 'Flight Speed (arena widths/s)', InputControlType::FLOAT, removeWhenEmpty: true),
            ] : []),
        ];

        return new RecordSchema(
            key: self::EFFECTS_KEY,
            entryNoun: 'effect',
            storage: RecordStorage::MAP_OWNED,
            relativePath: 'assets/' . EffectTimelineLibrary::DIRECTORY,
            fields: $fields,
            identityKey: 'id',
            blank: [
                'id' => 'new-effect',
                'fps' => 12,
                'lengthFrames' => 12,
                self::TRACKS_KEY => [[
                    'id' => 'glyph',
                    'type' => 'glyph',
                    'keyframes' => [['frame' => 0, 'duration' => 12, 'content' => '*', 'position' => ['x' => 0, 'y' => 0]]],
                ]],
                self::CUES_KEY => [],
            ],
            commandLists: [
                self::TRACKS_KEY => self::effectTrackList($graphical),
                self::CUES_KEY => self::effectCueList(),
                ...($graphical ? [
                    self::STAGE_SUBJECTS_KEY => self::stageSubjectList(),
                    self::STAGE_CAMERA_KEY => self::stageCameraList(),
                    self::STAGE_COVERS_KEY => self::stageCoverList(),
                    self::STAGE_ARENA_BACKDROPS_KEY => self::stageArenaBackdropList(),
                    self::RANGE_TIMING_KEYS => new RecordSubList(
                        key: self::RANGE_TIMING_KEYS, prefix: 'rangeKey', singular: 'range timing key',
                        fields: [
                            new RecordField('frame', 'Authored Frame', InputControlType::INTEGER),
                            new RecordField('at', 'Far Frame', InputControlType::INTEGER),
                        ],
                        blank: ['frame' => 1, 'at' => 1],
                        heading: 'Far Range Timing Keys',
                        removeWhenEmpty: true,
                    ),
                    self::REDUCED_MOTION_SAMPLES_KEY => self::reducedMotionSampleList(),
                ] : []),
            ],
            fieldsFor: static fn(array $payload): array => [
                ...$fields,
                ...($graphical && is_array($payload['stage'] ?? null) ? self::stageFields() : []),
                ...($graphical && self::offersArenaStageKey($payload, 'arenaLightingTracks', $playsStageInBattle)
                    ? [self::stageArenaLightingField()] : []),
                ...($graphical && ($payload[CutsceneAsset::SEQUENCE_KEY] ?? null) !== EffectPresentation::TERMINAL->value
                    ? [...$graphicalContactFields,
                        ...(($payload[$graphicalContact][BattleTargetContactSequence::RESULT_FIELD] ?? false) === true
                            ? [new RecordField($previewField, 'Contact Preview Pose',
                                options: ['', ...BattleBattlerReactionTrack::ROLES], removeWhenEmpty: true)] : [])] : []),
                ...(!$graphical && ($payload[CutsceneAsset::SEQUENCE_KEY] ?? null) !== EffectPresentation::GRAPHICAL->value
                    ? $terminalFields : []),
            ],
            prepareEdit: static function (array $edited, string $field) use ($intervalField, $contactField, $directionField, $staggerField, $graphicalContact, $resultField): array {
                if ($field === $resultField && ($edited[$graphicalContact][BattleTargetContactSequence::RESULT_FIELD] ?? false) !== true) {
                    unset($edited[$graphicalContact][BattleTargetContactSequence::PREVIEW_REACTION_FIELD]);
                }
                if ($field === $intervalField && !array_key_exists('intervalFrames', $edited[$contactField] ?? [])) {
                    unset($edited[$contactField]);
                }
                if ($field === $directionField || $field === $staggerField) {
                    $selectedMode = $field === $directionField ? 'direction' : 'intervalFrames';
                    $otherMode = $field === $directionField ? 'intervalFrames' : 'direction';
                    if (array_key_exists($selectedMode, $edited[$graphicalContact] ?? [])) {
                        unset($edited[$graphicalContact][$otherMode]);
                    } elseif (!array_key_exists($otherMode, $edited[$graphicalContact] ?? [])) {
                        unset($edited[$graphicalContact]);
                    }
                }

                return $edited;
            },
            commandListsFor: static fn(array $payload): array => [
                self::TRACKS_KEY, self::CUES_KEY,
                ...($graphical ? (is_array($payload['stage'] ?? null)
                    ? [...self::STAGE_LISTS, ...(self::offersArenaStageKey($payload, 'arenaBackdrops', $playsStageInBattle)
                        ? [self::STAGE_ARENA_BACKDROPS_KEY] : [])] : [self::RANGE_TIMING_KEYS]) : []),
                ...($graphical && self::offersReducedMotionSamples($payload) ? [self::REDUCED_MOTION_SAMPLES_KEY] : []),
            ],
        );
    }

    /**
     * The battle effect tracks only the graphical battle draws, as the Engine scopes them: authored in the
     * graphical editor, and always of the `graphical` presentation.
     *
     * @return list<string>
     */
    private static function getGraphicalTrackTypes(): array
    {
        return array_values(array_map(static fn(EffectTrackType $type): string => $type->value,
            array_filter(EffectTrackType::cases(), static fn(EffectTrackType $type): bool => $type->requiresGraphicalPresentation())));
    }

    /**
     * Returns the track list of an effect timeline: the keys every track
     * reads, an image track's sheet and cells as its own rows, and each
     * track's keyframes as a nested list of the keys its type reads.
     */
    public static function effectTrackList(bool $graphical = false): RecordSubList
    {
        $keyframes = self::effectKeyframeList();
        $glyphLane = EffectTrackType::GLYPH_LANE->value;
        // The two motion tracks read the same held samples, the whole field's with a scale besides: a motion
        // turned from one into the other keeps its samples, and a scale never goes to a battler with them.
        $motionSamples = self::battleMotionSamples();
        $fieldMotionSamples = self::fieldMotionSamples($motionSamples);
        $anchors = [
            new RecordField('anchor', 'Anchor', options: ['target', 'caster', 'screen'], removeWhenEmpty: true, displayDefault: 'target'),
            new RecordField('facing', 'Facing', options: ['', 'west', 'east'], removeWhenEmpty: true, displayDefault: '(undirected)'),
            // Battle only, with a facing: a stroke turns toward its recipient; a ward raised in
            // front of a battler turns toward that battler's opponents, wherever its caster stands.
            new RecordField('toward', 'Faces Toward',
                options: ['', ...array_map(static fn(EffectFacingTarget $target): string => $target->value, EffectFacingTarget::cases())],
                removeWhenEmpty: true, displayDefault: EffectFacingTarget::RECIPIENT->value),
        ];

        $identityFields = [
            new RecordField('id', 'Id'),
            new RecordField('type', 'Type', options: ['glyph', 'text', 'image', 'flash', 'shake',
                ...($graphical ? self::getGraphicalTrackTypes() : [$glyphLane])]),
        ];

        $variantFields = [
            'image' => static fn(array $entry): array => $graphical && self::isOnStage($entry)
                ? self::stageImageTrackFields()
                : self::withoutGroundSpanConflicts($graphical, $entry, [
                    new RecordField('anchor', 'Anchor', options: $graphical ? [...self::SUMMON_IMAGE_ANCHORS, 'target-group'] : ['target', 'caster', 'screen'],
                        removeWhenEmpty: true, displayDefault: 'target'), $anchors[1], $anchors[2],
                    ...self::imageTrackFields(sharedWithField: true, subjectOrder: self::supportsSubjectOrder($entry)),
                    ...($graphical ? self::groundAnchorFields($entry) : []),
                    ...($graphical ? self::battleFlightFields(is_string($entry['anchor'] ?? null) ? $entry['anchor'] : 'target') : [])]),
            'glyph' => $anchors,
            'text' => $anchors,
            'flash' => $anchors,
            'shake' => $anchors,
            ...(!$graphical ? [$glyphLane => [
                new RecordField('facing', 'Facing', options: ['west', 'east']),
                new RecordField('route', 'Lane Route', options: ['', EffectFlightRoute::HORIZONTAL_EXIT->value],
                    removeWhenEmpty: true, displayDefault: 'Selected group'),
            ]] : []),
            // A whole-field motion has no subject: its samples are all it holds.
            ...($graphical ? ['trail' => self::battleTrailFields(), 'tether' => self::battleTetherFields(), self::FIELD_MOTION_TRACK => [],
                self::BATTLER_MOTION_TRACK => self::battleBattlerMotionFields(),
                    self::BATTLER_REACTION_TRACK => [new RecordField('role', 'Reaction Pose', options: BattleBattlerReactionTrack::ROLES)]] : []),
        ];

        $presentationField = new RecordField('presentation', 'Presentation',
            options: ['all', ...array_column(EffectPresentation::cases(), 'value')],
            removeWhenEmpty: true, displayDefault: 'all');
        $terminalPresentation = new RecordField('presentation', 'Presentation',
            isReadOnly: true, displayDefault: EffectPresentation::TERMINAL->value);
        $motionFields = $graphical ? [self::trackMotionField()] : [];

        return new RecordSubList(
            key: self::TRACKS_KEY,
            prefix: 'track',
            singular: 'track',
            fields: $identityFields,
            blank: ['id' => 'track', 'type' => 'glyph', 'keyframes' => [['frame' => 0, 'duration' => 1, 'content' => '*', 'position' => ['x' => 0, 'y' => 0]]]],
            variants: $variantFields,
            getFields: static function (array $entry) use (
                $identityFields, $variantFields, $glyphLane, $graphical, $presentationField, $terminalPresentation, $motionFields
            ): array {
                $type = (string) ($entry['type'] ?? '');
                $specific = $variantFields[$type] ?? [];

                return [
                    ...$identityFields,
                    $type === $glyphLane && !$graphical ? $terminalPresentation : $presentationField,
                    ...$motionFields,
                    ...($specific instanceof \Closure ? $specific($entry) : $specific),
                ];
            },
            variantKey: 'type',
            nestedLists: [
                'image' => static fn(array $entry): RecordSubList => $graphical && self::isOnStage($entry)
                    ? self::stageImageKeyframeList() : self::effectImageKeyframeList(),
                'glyph' => $keyframes,
                'text' => $keyframes,
                'flash' => $keyframes,
                'shake' => $keyframes,
                ...(!$graphical ? [$glyphLane => self::glyphLaneKeyframeList()] : []),
                ...($graphical ? ['trail' => self::battleTrailBands(), 'tether' => self::battleTetherSamples(),
                    self::FIELD_MOTION_TRACK => $fieldMotionSamples, self::BATTLER_MOTION_TRACK => $motionSamples,
                    self::BATTLER_REACTION_TRACK => self::battlerReactionWindows()] : []),
            ],
            prepareEdit: static function (array $entry, string $field) use ($glyphLane): array {
                if ($field === 'type' && in_array($entry['type'] ?? null, [$glyphLane, ...self::getGraphicalTrackTypes()], true)) {
                    unset($entry['presentation']);
                }
                // A ground span is its tip: with the tip cleared, nothing of it is left to write, its orientation included.
                $groundSpan = EffectGroundSpan::exportContract();
                if ($field === self::getGroundSpanTipKey() && ! array_key_exists($groundSpan['tipField'], (array) ($entry[$groundSpan['field']] ?? []))) {
                    unset($entry[$groundSpan['field']]);
                }
                if ($field === self::getGroundSpanRevealKey() . '.startFrame'
                    && ! isset($entry[$groundSpan['field']][$groundSpan['revealField']]['startFrame'])) {
                    unset($entry[$groundSpan['field']][$groundSpan['revealField']]);
                }
                return $entry;
            },
        );
    }

    /**
     * A graphical image track's rows, less those a captured ground span leaves no place for. The Engine refuses
     * each field it lists as conflicting on a track that has a span, since the two captured grounds own where the
     * image goes; a row for one is offered only while the track still holds that field, so it can be cleared.
     * The Terminal editor has no ground span rows and keeps every row it has.
     *
     * @param array<string, mixed> $entry The track.
     * @param list<RecordField> $fields
     * @return list<RecordField>
     */
    private static function withoutGroundSpanConflicts(bool $graphical, array $entry, array $fields): array
    {
        $contract = $graphical ? EffectGroundSpan::exportContract() : null;
        if ($contract === null || ! array_key_exists($contract['field'], $entry)) {
            return $fields;
        }

        return array_values(array_filter($fields, static function (RecordField $field) use ($contract, $entry): bool {
            $owner = explode('.', $field->key)[0];

            return ! in_array($owner, $contract['conflictingTrackFields'], true) || array_key_exists($owner, $entry);
        }));
    }

    /** @return list<RecordField> */
    private static function groundAnchorFields(array $entry): array
    {
        $groundGroup = ($entry['anchor'] ?? null) === 'target-group' && ($entry['attachment'] ?? null) === 'ground';
        $groundRecipient = ($entry['anchor'] ?? null) === 'target' && ($entry['attachment'] ?? null) === 'ground';
        $groundSpan = EffectGroundSpan::exportContract();
        $spansGround = array_key_exists($groundSpan['field'], $entry);
        $reveal = $entry[$groundSpan['field']][$groundSpan['revealField']] ?? null;
        $revealKey = self::getGroundSpanRevealKey();
        // What the Engine requires of a track before it can hold a span, each value as the Engine exports it.
        $takesGroundSpan = in_array($entry['anchor'] ?? null, $groundSpan['anchors'], true)
            && array_all($groundSpan['requiredTrackValues'], static fn(mixed $value, string $field): bool =>
                $field === 'anchor' || ($entry[$field] ?? null) === $value);
        return [
            ...($groundGroup || $groundRecipient || array_key_exists('anchorLifetime', $entry) ? [
                // Every lifetime the Engine knows but the one a track has by naming none.
                new RecordField('anchorLifetime', 'Ground Anchor Lifetime',
                    options: $groundRecipient ? ['', EffectAnchorLifetime::TARGET_CAPTURE->value]
                        : ['', ...array_values(array_diff(array_column(EffectAnchorLifetime::cases(), 'value'), [EffectAnchorLifetime::FOLLOW->value]))],
                    removeWhenEmpty: true, displayDefault: EffectAnchorLifetime::FOLLOW->value),
            ] : []),
            ...(array_key_exists('span', $entry) || ($groundGroup && ($entry['fit'] ?? null) === CanvasImageFit::CONTAIN->value)
                ? [RecordField::boolean('span', 'Span Selected Targets')] : []),
            // A captured ground image fitted from the caster's ground to the group or to each selected recipient.
            // A point turns the span on;
            // cleared, the key goes whole ({@see effectTrackList()}).
            ...($spansGround || $takesGroundSpan
                ? [new RecordField(self::getGroundSpanTipKey(), 'Ground Span Tip (empty: no ground span)',
                    codec: RecordFieldCodec::NORMALIZED_POINT, removeWhenEmpty: true)] : []),
            ...($spansGround
                ? [new RecordField(self::getGroundSpanCasterPointKey(), 'Ground Span Caster Pose Point',
                    removeWhenEmpty: true)] : []),
            ...($spansGround && $groundRecipient
                ? [new RecordField($revealKey . '.startFrame', 'Ground Span Reveal Start Frame',
                    InputControlType::INTEGER, removeWhenEmpty: true)] : []),
            ...(is_array($reveal)
                ? [
                    new RecordField($revealKey . '.featherPixels', 'Ground Span Reveal Feather Pixels',
                        InputControlType::FLOAT, removeWhenEmpty: true),
                    new RecordField($revealKey . '.beforeContactOpacity', 'Ground Span Before Contact Opacity',
                        InputControlType::FLOAT, removeWhenEmpty: true),
                ] : []),
            // Which way up the span holds its image, among the Engine's orientations: the empty choice leaves the key
            // out, and the image is then held as the Engine's default holds it.
            ...($spansGround
                ? [new RecordField(self::getGroundSpanOrientationKey(), 'Ground Span Orientation', options: ['', ...$groundSpan['orientations']],
                    removeWhenEmpty: true, displayDefault: $groundSpan['defaultOrientation'])] : []),
            ...(array_key_exists('contactRail', $entry) || ($groundGroup && ($entry['anchorLifetime'] ?? null) === EffectAnchorLifetime::EFFECT_START->value)
                ? [
                    new RecordField('contactRail.left', 'Contact Rail Start U', InputControlType::FLOAT, removeWhenEmpty: true),
                    new RecordField('contactRail.right', 'Contact Rail End U', InputControlType::FLOAT, removeWhenEmpty: true),
                    new RecordField('contactRail.ridgeY', 'Contact Rail V', InputControlType::FLOAT, removeWhenEmpty: true),
                    new RecordField('contactRail.referenceHeight', 'Contact Rail Reference Height', InputControlType::FLOAT, removeWhenEmpty: true),
                ] : []),
        ];
    }

    /** @return list<RecordField> */
    private static function battleFlightFields(string $anchor, bool $trail = false): array
    {
        if (!in_array($anchor, ['caster', 'target'], true)) { return []; }
        return [
            RecordField::reference('attachmentPoint', 'Pose Point', ReferenceCatalog::BATTLE_POSE_POINTS, allowsNone: true, noneLabel: '(none)'),
            new RecordField('detachFrame', 'Detach Frame', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '(omitted)'),
            ...($anchor !== 'caster' ? [] : [
                new RecordField('flight.arrivalFrame', 'Arrival Frame', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '(omitted)'),
                ...($trail ? [] : [new RecordField('flight.holdFrame', 'Hold Frame', InputControlType::INTEGER,
                    removeWhenEmpty: true, displayDefault: '(omitted)')]),
                ...($trail ? [] : [new RecordField('flight.mode', 'Flight Mode', options: ['', ...array_column(EffectFlightMode::cases(), 'value')],
                    removeWhenEmpty: true, displayDefault: EffectFlightMode::PROJECTILE->value)]),
                new RecordField('flight.route', 'Flight Route', options: ['', ...array_column(EffectFlightRoute::cases(), 'value')],
                    removeWhenEmpty: true, displayDefault: EffectFlightRoute::WAYPOINTS->value),
                new RecordField('flight.contact', 'Straight Flight Contact', options: ['', ...array_column(EffectFlightContact::cases(), 'value')],
                    removeWhenEmpty: true, displayDefault: EffectFlightContact::EDGE->value),
                // What a straight flight does when no single ray reaches every selected target, by the Engine's policies.
                new RecordField('flight.fallback', 'Straight Flight Fallback',
                    options: ['', ...array_column(EffectStraightFlightFallback::cases(), 'value')],
                    removeWhenEmpty: true, displayDefault: '(none)'),
                ...($trail ? [] : [new RecordField('flight.tipX', 'Tip X', InputControlType::FLOAT, removeWhenEmpty: true)]),
                new RecordField('flight.curve.launchProgress', 'Curve Launch Control Progress', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('flight.curve.launchOffsetY', 'Curve Launch Control Y Offset', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('flight.curve.arrivalProgress', 'Curve Arrival Control Progress', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('flight.curve.arrivalOffsetY', 'Curve Arrival Control Y Offset', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('flight.farCurve.launchProgress', 'Far Curve Launch Control Progress', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('flight.farCurve.launchOffsetY', 'Far Curve Launch Control Y Offset', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('flight.farCurve.arrivalProgress', 'Far Curve Arrival Control Progress', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('flight.farCurve.arrivalOffsetY', 'Far Curve Arrival Control Y Offset', InputControlType::FLOAT, removeWhenEmpty: true),
            ]),
        ];
    }

    /** @return list<RecordField> */
    private static function battleTrailFields(): array
    {
        $profile = [
            'length' => 'Maximum Tail Length', 'spacing' => 'Dab Spacing',
            'startRadius' => 'Tail Radius', 'endRadius' => 'Head Radius', 'radiusPower' => 'Radius Curve',
            'startOpacity' => 'Tail Opacity', 'endOpacity' => 'Head Opacity', 'opacityPower' => 'Opacity Curve',
            'fadeLengthRatio' => 'Tail Length at End of Fade', 'brush.falloff' => 'Radial Falloff',
        ];

        return [
            ...self::battleFlightFields('caster', trail: true),
            new RecordField('flight.bystanderClearance', 'Bystander Clearance', InputControlType::FLOAT, removeWhenEmpty: true),
            new RecordField('fadeEndFrame', 'Fade End (Exclusive)', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('depth', 'Depth', options: ['behind', 'front'], removeWhenEmpty: true, displayDefault: 'front'),
            ...array_map(static fn(string $key, string $label): RecordField => new RecordField(
                'profile.' . $key, $label, InputControlType::FLOAT, removeWhenEmpty: true), array_keys($profile), array_values($profile)),
            new RecordField('profile.brush.alphaSteps', 'Alpha Steps', InputControlType::INTEGER, removeWhenEmpty: true),
            new RecordField('profile.brush.minimumAlpha', 'Minimum Alpha Step', InputControlType::INTEGER, removeWhenEmpty: true),
        ];
    }

    /** @return list<RecordField> */
    private static function battleTetherFields(): array
    {
        return [
            RecordField::reference('grip', 'Grip Pose Point', ReferenceCatalog::BATTLE_POSE_POINTS),
            RecordField::reference('guide', 'Guide Pose Point', ReferenceCatalog::BATTLE_POSE_POINTS, allowsNone: true),
            new RecordField('guideGripLift', 'Guide Curve Lift at Grip', InputControlType::FLOAT, removeWhenEmpty: true),
            new RecordField('guideHandLift', 'Guide Curve Lift at Hand', InputControlType::FLOAT, removeWhenEmpty: true),
            new RecordField('guideGripOffset', 'Guide Curve Offset Toward Target at Grip', InputControlType::FLOAT, removeWhenEmpty: true),
            new RecordField('guideHandOffset', 'Guide Curve Offset Toward Target at Hand', InputControlType::FLOAT, removeWhenEmpty: true),
            new RecordField('curveFirstProgress', 'First Main Curve Control Progress', InputControlType::FLOAT, removeWhenEmpty: true),
            new RecordField('curveSecondProgress', 'Second Main Curve Control Progress', InputControlType::FLOAT, removeWhenEmpty: true),
            RecordField::reference('head', 'Head Image', 'png_assets'),
            new RecordField('headPivot', 'Head Connection Pivot', codec: RecordFieldCodec::NORMALIZED_POINT),
            RecordField::reference('links', 'Two-cell Link Image', 'png_assets'),
            new RecordField('headHeight', 'Head Height', InputControlType::FLOAT),
            new RecordField('linkHeight', 'Link Height', InputControlType::FLOAT),
            new RecordField('linkSpacing', 'Link Spacing', InputControlType::FLOAT),
            new RecordField('clearance', 'Bystander Clearance', InputControlType::FLOAT, removeWhenEmpty: true),
            new RecordField('depth', 'Head Depth', options: ['behind', 'front'], removeWhenEmpty: true, displayDefault: 'front'),
            new RecordField('linkDepth', 'Link Depth', options: ['behind', 'front'], removeWhenEmpty: true),
        ];
    }

    private static function battleTetherSamples(): RecordSubList
    {
        return new RecordSubList(
            key: 'keyframes',
            prefix: 'keyframe',
            singular: 'tether sample',
            fields: [
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('duration', 'Duration', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '1'),
                new RecordField('x', 'Head Offset Toward Target', InputControlType::FLOAT),
                new RecordField('y', 'Head Vertical Offset', InputControlType::FLOAT),
                new RecordField('targetWeight', 'Target Attraction', InputControlType::FLOAT),
                new RecordField('rotation', 'Head Rotation', InputControlType::INTEGER),
                new RecordField('lift', 'Chain Curve Lift', InputControlType::FLOAT),
                new RecordField('guideWeight', 'Guide Engagement', InputControlType::FLOAT, removeWhenEmpty: true),
                new RecordField('approach', 'Head Approach Fraction', InputControlType::FLOAT, removeWhenEmpty: true),
            ],
            blank: ['frame' => 0, 'x' => 0, 'y' => 0, 'targetWeight' => 0, 'rotation' => 0, 'lift' => 0],
        );
    }

    /**
     * Whom a battler motion track moves and how its samples' X is read, as the Engine's
     * `BattleBattlerMotionTrack` reads them. The track names its battler: the Engine gives it none. A
     * space left out is the canvas, where X runs to the right of the screen; among opponents X runs from
     * the moved battler toward the side it fights, so a negative X pushes either side back from the other.
     * Y runs down the screen in both.
     *
     * @return list<RecordField>
     */
    private static function battleBattlerMotionFields(): array
    {
        return [
            new RecordField('anchor', 'Moved Battler', options: array_column(BattleMotionAnchor::cases(), 'value')),
            new RecordField('space', 'Offset Space', options: ['', ...array_column(BattleMotionSpace::cases(), 'value')],
                removeWhenEmpty: true, displayDefault: BattleMotionSpace::CANVAS->value),
        ];
    }

    /**
     * The held samples of a whole-field motion, as the Engine's `BattleFieldMotionTrack` reads them: a
     * battler motion's samples ({@see battleMotionSamples()}), each with an optional `payload.scale`. The
     * scale is the battlefield camera's: one factor for both axes about the centre of the logical field,
     * applied before the sample's offset. A sample that names none is drawn at the field's own size, and
     * no earlier sample's scale carries into it. The Engine alone says which factors it takes (finite,
     * above zero, at most its `CanvasGroupScale::MAX_FACTOR`) and whether a sample's offset and scale leave
     * the battlefield covered; the row holds what the author gives it.
     */
    private static function fieldMotionSamples(RecordSubList $motionSamples): RecordSubList
    {
        return $motionSamples->extendWith('payload.y',
            new RecordField('payload.scale', 'Scale', InputControlType::FLOAT, removeWhenEmpty: true, displayDefault: '1'));
    }

    /**
     * The held samples of a battler motion, as the Engine's `EffectMotionSamples` reads them: an offset in
     * logical pixels, fractions allowed, from a frame for a duration (one frame when omitted). A sample
     * that is not enabled moves nothing. A whole-field motion reads the same samples with a scale besides
     * ({@see fieldMotionSamples()}); a battler is moved rigidly and its samples hold none.
     */
    private static function battleMotionSamples(): RecordSubList
    {
        return new RecordSubList(
            key: 'keyframes',
            prefix: 'keyframe',
            singular: 'motion sample',
            fields: [
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('duration', 'Duration', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '1'),
                new RecordField('payload.x', 'Offset X', InputControlType::FLOAT),
                new RecordField('payload.y', 'Offset Y', InputControlType::FLOAT),
                RecordField::boolean('visible', 'Enabled', displayDefault: 'true'),
            ],
            blank: ['frame' => 0, 'payload' => ['x' => 0, 'y' => 0]],
        );
    }

    private static function battlerReactionWindows(): RecordSubList
    {
        return new RecordSubList(
            key: 'keyframes',
            prefix: 'keyframe',
            singular: 'reaction window',
            fields: [
                new RecordField('frame', 'Start Frame', InputControlType::INTEGER),
                new RecordField('duration', 'Duration', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '1'),
            ],
            blank: ['frame' => 0],
        );
    }

    private static function battleTrailBands(): RecordSubList
    {
        return new RecordSubList(
            key: 'profile.brush.bands',
            prefix: 'band',
            singular: 'colour band',
            fields: [],
            blank: ['until' => 1, 'color' => ['kind' => 'rgb', 'r' => 255, 'g' => 255, 'b' => 255]],
            prepareEdit: static function (array $entry, string $field): array {
                if ($field === 'color.kind') {
                    $color = $entry['color'];
                    $entry['color'] = $color['kind'] === 'rgb'
                        ? ['kind' => 'rgb', 'r' => $color['r'] ?? 255, 'g' => $color['g'] ?? 255, 'b' => $color['b'] ?? 255]
                        : ['kind' => $color['kind'], 'index' => $color['index'] ?? 0];
                }

                return $entry;
            },
            getFields: static fn(array $entry): array => [
                new RecordField('until', 'Radius Boundary', InputControlType::FLOAT),
                new RecordField('color.kind', 'Colour Kind', options: ['rgb', 'ansi16', 'ansi256']),
                ...(($entry['color']['kind'] ?? 'rgb') === 'rgb'
                    ? [new RecordField('color.r', 'Red', InputControlType::INTEGER),
                        new RecordField('color.g', 'Green', InputControlType::INTEGER),
                        new RecordField('color.b', 'Blue', InputControlType::INTEGER)]
                    : [new RecordField('color.index', 'Palette Index', InputControlType::INTEGER)]),
            ],
        );
    }

    /**
     * Returns the keyframes of an effect's glyph, text, flash or shake
     * track. A position is `x` and `y`, as the Engine reads it.
     */
    public static function effectKeyframeList(): RecordSubList
    {
        return new RecordSubList(
            key: 'keyframes',
            prefix: 'keyframe',
            singular: 'keyframe',
            fields: [
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('duration', 'Duration', InputControlType::INTEGER),
                new RecordField('position.x', 'Position X', InputControlType::INTEGER),
                new RecordField('position.y', 'Position Y', InputControlType::INTEGER),
                new RecordField('content', 'Content', InputControlType::MULTILINE, removeWhenEmpty: true),
                new RecordField('assetId', 'Asset Id', removeWhenEmpty: true),
                new RecordField('color', 'Color', removeWhenEmpty: true),
                RecordField::boolean('visible', 'Visible'),
                new RecordField('zIndex', 'Z Index', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '0'),
                new RecordField('payload', 'Payload', codec: RecordFieldCodec::KEY_VALUES, removeWhenEmpty: true),
            ],
            blank: ['frame' => 0, 'duration' => 1, 'content' => '*', 'position' => ['x' => 0, 'y' => 0]],
        );
    }

    private static function glyphLaneKeyframeList(): RecordSubList
    {
        return new RecordSubList(
            key: 'keyframes',
            prefix: 'keyframe',
            singular: 'keyframe',
            fields: [
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('duration', 'Duration', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '1'),
                new RecordField('payload.head', 'Head', InputControlType::MULTILINE, codec: RecordFieldCodec::LINES),
                new RecordField('payload.shaft', 'Shaft', InputControlType::MULTILINE, codec: RecordFieldCodec::LINES),
                new RecordField('payload.reach', 'Reach (0–1)', InputControlType::FLOAT, removeWhenEmpty: true, displayDefault: '1'),
                new RecordField('color', 'Color', options: ['', ...array_map(
                    static fn(\Ichiloto\Engine\IO\Enumerations\Color $color): string => strtolower($color->name),
                    \Ichiloto\Engine\IO\Enumerations\Color::cases())], removeWhenEmpty: true),
                RecordField::boolean('visible', 'Visible'),
            ],
            blank: ['frame' => 0, 'duration' => 1, 'payload' => ['head' => ['<'], 'shaft' => ['-']]],
        );
    }

    /**
     * An image keyframe's own image: a PNG under the asset root picked with
     * the shared asset picker, or none, so the keyframe shows its track's
     * default. A keyframe never inherits an earlier keyframe's image, and its
     * sheet frame is a cell of whichever image it shows, on the track's grid.
     */
    public static function imageKeyframeAssetField(): RecordField
    {
        return RecordField::reference('asset', 'Image', 'png_assets', allowsNone: true, noneLabel: self::KEYFRAME_IMAGE_TRACK_DEFAULT);
    }

    /**
     * Returns the keyframes of an effect's image track: which image and
     * sheet frame show, where, and (battle only) whether it is flipped.
     */
    public static function effectImageKeyframeList(): RecordSubList
    {
        return new RecordSubList(
            key: 'keyframes',
            prefix: 'keyframe',
            singular: 'keyframe',
            fields: [
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('duration', 'Duration', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '1'),
                self::imageKeyframeAssetField(),
                new RecordField('sourceFrame', 'Sheet Frame', InputControlType::INTEGER),
                new RecordField('position.x', 'Position X', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '0'),
                new RecordField('position.y', 'Position Y', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '0'),
                RecordField::boolean('flipX', 'Flip Horizontally'),
                RecordField::boolean('flipY', 'Flip Vertically'),
            ],
            blank: ['frame' => 0, 'sourceFrame' => 0],
        );
    }

    /**
     * Returns the cue list of an effect timeline. The field plays only
     * `playSound`; battle plays every type.
     */
    public static function effectCueList(): RecordSubList
    {
        return new RecordSubList(
            key: self::CUES_KEY,
            prefix: 'cue',
            singular: 'cue',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('type', 'Type', options: ['playSound', 'applyEffect', 'showMessage', 'flash', 'shake']),
                new RecordField('payload', 'Payload', codec: RecordFieldCodec::KEY_VALUES, removeWhenEmpty: true),
            ],
            blank: ['id' => 'cue', 'frame' => 0, 'type' => 'playSound', 'payload' => []],
        );
    }

    /**
     * Returns the track list of a summon timeline, each track owning its
     * keyframes as a nested list.
     */
    /**
     * An image track's own fields, the same on an effect and a summon: the
     * sheet it draws from, its depth, its normalized pivot and (in battle)
     * the battler point it is placed on. An effect may be used in both field
     * and battle: omission keeps the consumer's default, not an authored pivot.
     *
     * @return list<RecordField>
     */
    public static function imageTrackFields(bool $sharedWithField = false, bool $subjectOrder = false): array
    {
        return [
            // The default image for keyframes that name none; a track whose keyframes each name one needs no default.
            RecordField::reference('asset', 'Default Image', 'png_assets', allowsNone: true, noneLabel: self::TRACK_IMAGE_NONE),
            new RecordField('sheet.columns', 'Sheet Columns', InputControlType::INTEGER, displayDefault: '1'),
            new RecordField('sheet.rows', 'Sheet Rows', InputControlType::INTEGER, displayDefault: '1'),
            new RecordField('cells.width', 'Cell Width', InputControlType::INTEGER, displayDefault: '1'),
            new RecordField('cells.height', 'Cell Height', InputControlType::INTEGER, displayDefault: '1'),
            // How a sheet cell fills its cells: stretched to them, or kept to its
            // own proportions inside them (the empty choice removes it: stretched).
            new RecordField('fit', 'Fit', options: ['', ...array_map(static fn(CanvasImageFit $fit): string => $fit->value, CanvasImageFit::cases())],
                removeWhenEmpty: true, displayDefault: '(' . CanvasImageFit::STRETCH->value . ')'),
            new RecordField('depth', 'Depth', options: [EffectImageDepth::FRONT->value, EffectImageDepth::BEHIND->value,
                ...($subjectOrder ? [EffectImageDepth::SUBJECT_FRONT->value] : [])],
                removeWhenEmpty: true, displayDefault: EffectImageDepth::FRONT->value),
            // Attachments are battle-only; a field image has only its pivot.
            new RecordField('attachment', $sharedWithField ? 'Attachment (battle only)' : 'Attachment',
                options: ['', ...array_map(static fn(EffectImageAttachment $attachment): string => $attachment->value, EffectImageAttachment::cases())],
                removeWhenEmpty: true, displayDefault: '(center)'),
            // Keep context-dependent defaults descriptive, never write one into
            // a shared effect just because it was opened in a particular preview.
            new RecordField('pivot', $sharedWithField ? 'Pivot (empty: field 0.5, 1; battle 0.5, 0.5)' : 'Pivot',
                codec: RecordFieldCodec::NORMALIZED_POINT, removeWhenEmpty: true,
                displayDefault: $sharedWithField ? '(field 0.5, 1; battle 0.5, 0.5)' : '0.5, 0.5'),
        ];
    }

    /**
     * A summon's tracks. Glyph and text tracks keep the summon's own screen
     * positions; an image track is an effect image track, placed on its
     * anchor (the target, by default) with the effect schema's fields and
     * keyframes, so a summon's art is authored as any effect's is.
     */
    public static function trackList(bool $graphical = false): RecordSubList
    {
        return new RecordSubList(
            key: self::TRACKS_KEY,
            prefix: 'track',
            singular: 'track',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('type', 'Type', options: ['glyph', 'text', 'image', 'flash', 'shake'], removeWhenEmpty: true, displayDefault: 'glyph'),
                // Which renderers draw the track: every one, or only the terminal or the graphical.
                new RecordField('presentation', 'Presentation',
                    options: ['all', ...array_map(static fn(EffectPresentation $presentation): string => $presentation->value, EffectPresentation::cases())],
                    removeWhenEmpty: true, displayDefault: 'all'),
                ...($graphical ? [self::trackMotionField()] : []),
            ],
            blank: ['type' => 'glyph', 'id' => 'track', 'keyframes' => []],
            // On a graphical stage, art is placed in stage units on a subject,
            // not on a battler; elsewhere it sits on its battle anchor.
            variants: ['image' => static fn(array $entry): array => self::isOnStage($entry) ? self::stageImageTrackFields() : [
                new RecordField('anchor', 'Anchor', options: self::SUMMON_IMAGE_ANCHORS, removeWhenEmpty: true, displayDefault: 'target'),
                // Battle only: the way the art is drawn; the battle mirrors it for a summon cast the other way.
                new RecordField('facing', 'Facing', options: ['', 'west', 'east'], removeWhenEmpty: true, displayDefault: '(undirected)'),
                ...self::imageTrackFields(subjectOrder: self::supportsSubjectOrder($entry)),
            ]],
            variantKey: 'type',
            nestedLists: [
                'image' => static fn(array $entry): RecordSubList => self::isOnStage($entry) ? self::stageImageKeyframeList() : self::effectImageKeyframeList(),
                // A track whose type is left out is a glyph track.
                '' => self::keyframeList(),
                'glyph' => self::keyframeList(),
                'text' => self::keyframeList(),
                'flash' => self::keyframeList(),
                'shake' => self::keyframeList(),
            ],
        );
    }

    /** Whether a summon image track is placed on its sequence's graphical stage. */
    private static function isOnStage(array $track): bool
    {
        return ($track['anchor'] ?? null) === 'stage';
    }

    private static function supportsSubjectOrder(array $track): bool
    {
        $anchor = $track['anchor'] ?? 'target';
        return is_string($anchor) && EffectImageDepth::supportsSubjectOrder($anchor)
            && !array_key_exists('detachFrame', $track) && !array_key_exists('flight', $track);
    }

    /**
     * A summon image track on the stage: its sheet and how a cell fills its
     * box, the subject and named point it stands on (else the stage origin),
     * an offset and box in stage units, and its depth among the stage's art.
     * Battler geometry (cells, facing, battler attachment) does not apply.
     *
     * @return list<RecordField>
     */
    public static function stageImageTrackFields(): array
    {
        $byKey = [];

        foreach (self::imageTrackFields() as $field) {
            $byKey[$field->key] = $field;
        }

        return [
            new RecordField('anchor', 'Anchor', options: self::SUMMON_IMAGE_ANCHORS, removeWhenEmpty: true, displayDefault: 'target'),
            $byKey['asset'],
            $byKey['sheet.columns'],
            $byKey['sheet.rows'],
            $byKey['fit'],
            $byKey['pivot'],
            RecordField::reference('placement.subject', 'Subject', 'stage_subjects', allowsNone: true, noneLabel: '(stage origin)'),
            RecordField::reference('placement.attachment', 'Subject Point', 'stage_attachments', allowsNone: true, noneLabel: "(the subject's pivot)"),
            new RecordField('placement.position', 'Offset', codec: RecordFieldCodec::COORDINATES, removeWhenEmpty: true, displayDefault: '0, 0'),
            new RecordField('placement.size', 'Size', codec: RecordFieldCodec::SIZE, removeWhenEmpty: true, displayDefault: "(the subject's size)"),
            new RecordField('zIndex', 'Z Index', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '0'),
        ];
    }

    /**
     * The keyframes of an image on the stage: which sheet cell shows, its
     * offset in stage units, how opaque it is, and whether it is flipped.
     */
    public static function stageImageKeyframeList(): RecordSubList
    {
        return new RecordSubList(
            key: 'keyframes',
            prefix: 'keyframe',
            singular: 'keyframe',
            fields: [
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('duration', 'Duration', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '1'),
                self::imageKeyframeAssetField(),
                new RecordField('sourceFrame', 'Sheet Frame', InputControlType::INTEGER),
                new RecordField('position', 'Offset', codec: RecordFieldCodec::COORDINATES, removeWhenEmpty: true, displayDefault: '0, 0'),
                new RecordField('opacity', 'Opacity', InputControlType::FLOAT, removeWhenEmpty: true, displayDefault: '1'),
                RecordField::boolean('flipX', 'Flip Horizontally'),
                RecordField::boolean('flipY', 'Flip Vertically'),
            ],
            blank: ['frame' => 0, 'sourceFrame' => 0],
        );
    }

    /**
     * Returns the keyframe list of a track: every engine keyframe field.
     */
    public static function keyframeList(): RecordSubList
    {
        return new RecordSubList(
            key: 'keyframes',
            prefix: 'keyframe',
            singular: 'keyframe',
            fields: [
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('duration', 'Duration', InputControlType::INTEGER),
                new RecordField('position', 'Position', codec: RecordFieldCodec::POINT, removeWhenEmpty: true),
                new RecordField('content', 'Content', InputControlType::MULTILINE, removeWhenEmpty: true),
                new RecordField('assetId', 'Asset Id', removeWhenEmpty: true),
                new RecordField('color', 'Color', removeWhenEmpty: true),
                RecordField::boolean('visible', 'Visible'),
                new RecordField('zIndex', 'Z Index', InputControlType::INTEGER, removeWhenEmpty: true, displayDefault: '0'),
                new RecordField('blendMode', 'Blend Mode', removeWhenEmpty: true),
                new RecordField('easing', 'Easing', removeWhenEmpty: true),
                new RecordField('payload', 'Payload', codec: RecordFieldCodec::KEY_VALUES, removeWhenEmpty: true),
            ],
            blank: ['frame' => 0, 'duration' => 1, 'content' => '*', 'position' => [0, 0]],
        );
    }

    /**
     * Returns the cue list of a summon timeline.
     */
    public static function cueList(): RecordSubList
    {
        return new RecordSubList(
            key: self::CUES_KEY,
            prefix: 'cue',
            singular: 'cue',
            fields: [
                new RecordField('id', 'Id'),
                new RecordField('frame', 'Frame', InputControlType::INTEGER),
                new RecordField('type', 'Type', options: ['applyEffect', 'showMessage', 'playSound', 'shake', 'flash', 'restoreBattlefield'], removeWhenEmpty: true, displayDefault: 'showMessage'),
                new RecordField('payload', 'Payload', codec: RecordFieldCodec::KEY_VALUES, removeWhenEmpty: true),
            ],
            blank: ['id' => 'cue', 'frame' => 0, 'type' => 'showMessage', 'payload' => []],
        );
    }
}
