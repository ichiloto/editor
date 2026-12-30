<?php

declare(strict_types=1);

namespace Ichiloto\Editor\Cutscenes\Preview;

use Ichiloto\Engine\Animations\ActionAnimationResolver;
use Ichiloto\Engine\Animations\ActionMovement;
use Ichiloto\Engine\Animations\AnimationLibrary;
use Ichiloto\Engine\Animations\SourceEffectAnchor;
use Ichiloto\Engine\Animations\Timelines\CompiledEffectTimeline;
use Ichiloto\Engine\Animations\Timelines\EffectGroundSpan;
use Ichiloto\Engine\Animations\Timelines\EffectPresentation;
use Ichiloto\Engine\Battle\Actions\CrisisSkillBattleAction;
use Ichiloto\Engine\Battle\BattleCommandCatalog;
use Ichiloto\Engine\Battle\BattleCommandType;
use Ichiloto\Engine\Battle\BattlePacing;
use Ichiloto\Engine\Battle\BattleTargetPolicy;
use Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback;
use Ichiloto\Engine\Battle\Presentation\BattleCommandPreview;
use Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline;
use Ichiloto\Engine\Battle\Presentation\BattlePoseRole;
use Ichiloto\Engine\Battle\Presentation\BattlePresentationCatalog;
use Ichiloto\Engine\Battle\Presentation\BattleTravelPlan;
use Ichiloto\Engine\Battle\Presentation\GraphicalBattlePresentation;
use Ichiloto\Engine\Core\GameState;
use Ichiloto\Engine\Entities\Character;
use Ichiloto\Engine\Entities\Enumerations\ItemScopeNumber;
use Ichiloto\Engine\Entities\Skills\SkillCatalog;
use Ichiloto\Engine\Rendering\Presentation\PresentationSession;
use Ichiloto\Engine\Rendering\Sprites\PngAssetPreflight;
use Ichiloto\Engine\Rendering\Transport\RendererSessionConfig;
use Ichiloto\Engine\Scenes\Battle\BattleConfig;
use Ichiloto\Engine\Util\Interfaces\ConfigInterface;
use InvalidArgumentException;
use RuntimeException;

/**
 * A battle effect as a battle plays it, frame by frame, for its editors, in
 * one presentation: in an action that actually plays it, found by the
 * Engine's own animation selection among what the battle test party can do
 * (its attacks, skills, magic, items and authored Super Move techniques; a summon is previewed as a summon),
 * with the animation's other effect beside it, the action's pose and the
 * project's battle pacing. Nothing is invented: an effect no such action
 * plays has no battle preview. Each frame comes from the production
 * playback and presentation; nothing is resolved, spent or played aloud.
 */
final class EffectBattlePreview
{
    /** The command's length, in command frames at {@see BattleCommandTimeline::FPS}. */
    public int $totalFrames { get => $this->preview->totalFrames; }

    /**
     * Whether the command draws a captured ground span: a drawing of its timeline carries the Engine's field
     * for one ({@see EffectGroundSpan::exportContract()}).
     */
    private bool $drawsGroundSpan {
        get => array_any($this->plan->timeline->playbackSegments, static fn(array $segment): bool => array_any($segment['drawCommands'] ?? [],
            static fn(array $command): bool => isset($command['payload'][EffectGroundSpan::exportContract()['field']])));
    }

    /** @var array<int, list<string>> The Engine's ground span placement diagnostics, with motion (0) and reduced (1). */
    private array $groundSpanDiagnostics = [];

    /**
     * @param string $lane `source` or `target`: where the effect plays in the action shown.
     * @param list<array{caster: string, action: string, lane: string}> $contexts Every action of the party that plays it.
     * @param int $binding Which of them is shown.
     * @param list<string> $targets
     * @param list<array{name: string, side: string, position: array{row: string, lane: int}|null, travelFailure?: string}> $targetOptions
     * @param array<string, array{start: int, length: int}> $phases
     * @param int $laneFrames How many frames the effect itself has, in the lane it plays in.
     * @param GraphicalBattlePresentation|null $graphical The graphical battle the command plays in; null in the Terminal.
     * @param list<\Ichiloto\Engine\Entities\Interfaces\CharacterInterface> $targetBattlers The selected targets.
     */
    private function __construct(
        private readonly BattleCommandPreview $preview,
        private readonly BattleCommandTimeline $plan,
        public readonly string $lane,
        public readonly array $contexts,
        public readonly int $binding,
        public readonly string $caster,
        public readonly array $targets,
        public readonly array $targetOptions,
        public readonly ?int $targetIndex,
        public readonly array $phases,
        public readonly SourceEffectAnchor $sourceEffectAnchor,
        private readonly int $laneFrames,
        private readonly ?GraphicalBattlePresentation $graphical,
        private readonly Character $casterBattler,
        private readonly array $targetBattlers,
        private readonly BattlePoseRole $role,
    ) {
    }

    /**
     * @param callable(string, EffectPresentation): CompiledEffectTimeline $compile An effect by id, compiled for battle, as it stands.
     * @param BattlePresentationCatalog|null $catalog The battle presentation, which a graphical preview requires.
     * @param int $binding Which of the actions that play the effect to show; the first when it is out of range.
     * @throws InvalidArgumentException When no action of the battle test party plays the effect.
     */
    public static function create(
        string $effectId,
        BattleConfig $battle,
        SkillCatalog $skills,
        AnimationLibrary $animations,
        BattlePacing $pacing,
        ?BattlePresentationCatalog $catalog,
        string $assetRoot,
        EffectPresentation $presentation,
        callable $compile,
        int $binding = 0,
        bool $reducedMotion = false,
        ?int $targetIndex = null,
        ?ConfigInterface $configuration = null,
    ): self {
        $state = new GameState();
        $found = [];
        foreach ($battle->partyRoster->battlers as $caster) {
            if (! $caster instanceof Character) {
                continue;
            }
            $candidates = [];
            foreach ([BattleCommandType::ATTACK, BattleCommandType::SKILL, BattleCommandType::MAGIC, BattleCommandType::ITEM] as $type) {
                foreach (BattleCommandCatalog::buildOptions($caster, $battle->party, $type->label(), [], $state) as $option) {
                    // A summon's choreography is previewed as the summon, not through an animation.
                    if (! $option->action instanceof CrisisSkillBattleAction && ! $skills->isSummonAction($option->action->name)) {
                        $candidates[] = $option->action;
                    }
                }
            }
            // Preview the actor's authored forms without changing their health, states or world flags.
            $superMove = $caster->crisisAbility;
            if ($superMove !== null && $caster->battleCommandLoadout?->allowsCommand(BattleCommandType::ATTACK) !== false) {
                foreach ($superMove->getVariantSkills($skills) as $skill) {
                    $candidates[] = new CrisisSkillBattleAction($skill, $superMove, $caster->actorId);
                }
            }
            foreach (ActionAnimationResolver::findEffectBindings($effectId, $animations, $caster, $candidates) as $match) {
                $found[] = [...$match, 'caster' => $caster];
            }
        }
        if ($found === []) {
            throw new InvalidArgumentException(sprintf('No action of the battle test party plays %s in battle, so it has no battle preview.', $effectId));
        }
        $binding = $binding >= 0 && $binding < count($found) ? $binding : 0;
        ['lane' => $lane, 'animation' => $animation, 'action' => $action, 'caster' => $caster] = $found[$binding];

        // A battle without an available graphical arena runs the Terminal presentation.
        $graphical = $presentation === EffectPresentation::GRAPHICAL && $catalog !== null
            ? GraphicalBattlePresentation::prepare($battle, $catalog, $assetRoot, $configuration) : null;
        if ($presentation === EffectPresentation::GRAPHICAL && $catalog !== null && $graphical === null) {
            $presentation = EffectPresentation::TERMINAL;
        }
        // The animation's two effects as the battle plays them in the selected presentation.
        $source = $animation->sourceEffect === null ? null : $compile($animation->sourceEffect, $presentation);
        $target = $animation->targetEffect === null ? null : $compile($animation->targetEffect, $presentation);
        // The action's own binding sizes the target effect, so each grade previews at its authored scale. A graphical
        // battle starts the caster effect where the animation anchors it, as the battle does; the terminal keeps its
        // own source phase. The command's own target boundary then drives the pose's impact entry too.
        $anchor = $presentation === EffectPresentation::GRAPHICAL || ($animation->flashStep?->useTargetTimelineClock ?? false)
            ? $animation->sourceEffectAnchor : SourceEffectAnchor::SOURCE;
        $role = BattlePoseRole::getForAction($action);
        // The same stable actor binding used by production supplies the complete post-impact recovery.
        $poses = $graphical === null ? null : ($catalog->actorPoses[$caster->actorId] ?? null);
        $pose = $poses?->getPose($role);
        $allies = $battle->partyRoster->battlers;
        $opponents = $battle->troop->members->toArray();
        $selectable = $action->targetScope->number === ItemScopeNumber::ONE
            ? BattleTargetPolicy::getEligibleTargets($action->targetScope, $caster, $allies, $opponents, $battle->formation, $action->targeting)
            : [];
        if ($targetIndex !== null && !isset($selectable[$targetIndex])) {
            throw new InvalidArgumentException('Choose a target from the current action and formation.');
        }
        $targetIndex ??= $selectable === [] ? null : 0;
        $targets = BattleTargetPolicy::resolveTargets($action->targetScope, $caster, $allies, $opponents,
            $targetIndex === null ? [] : [$selectable[$targetIndex]], formation: $battle->formation, targeting: $action->targeting);
        if ($targets === []) {
            throw new InvalidArgumentException(sprintf('%s has no one to act on in the battle test.', $action->name));
        }

        $targetOptions = array_map(static fn($target): array => [
            'name' => $target->name,
            'side' => in_array($target, $allies, true) ? 'ally' : 'enemy',
            'position' => $battle->formation->getPosition($target)?->toArray(),
        ], $selectable);
        $travel = null;
        if (!$reducedMotion && $graphical !== null && $animation->movement->usesTargetRoute()) {
            // Check the other targets against the same artwork snapshot as the route the preview draws.
            [$travel, $targetOptions] = PngAssetPreflight::runWithSnapshot(static function () use (
                $graphical, $caster, $action, $animation, $targets, $targetOptions, $selectable, $targetIndex,
            ): array {
                $planTravel = static fn(array $recipients): BattleTravelPlan => $graphical->planActionTravel(
                    $caster, $recipients, $action, animationId: $animation->id, movement: $animation->movement);
                $travel = $planTravel($targets);
                if ($animation->movement === ActionMovement::FLASH_STEP_PAST_TARGET) {
                    foreach ($selectable as $index => $recipient) {
                        try {
                            $route = $index === $targetIndex ? $travel : $planTravel([$recipient]);
                            $failure = $route->failure?->value;
                        } catch (InvalidArgumentException|RuntimeException $invalid) {
                            $failure = $invalid->getMessage();
                        }
                        if ($failure !== null) { $targetOptions[$index]['travelFailure'] = $failure; }
                    }
                }
                return [$travel, $targetOptions];
            });
        }
        $actionPoseOverride = $poses?->getAnimationPose($animation->id);
        $flashStep = $travel?->isPossible ? $animation->flashStep : null;
        if ($flashStep !== null && !$flashStep->supportsPose($actionPoseOverride)) {
            throw new InvalidArgumentException('Flash step requires action transit cells and a planted first frame.');
        }
        $moveRole = BattlePoseRole::getForMovement($animation->movement, $travel);
        $returnRole = BattlePoseRole::getForMovement($animation->movement, $travel, returning: true);
        $movePose = $moveRole === null ? null : $poses?->getPose($moveRole);
        $returnPose = $returnRole === null ? null : $poses?->getPose($returnRole);
        $movementPoses = !$reducedMotion && ($movePose !== null || $returnPose !== null);
        $plan = new BattleCommandTimeline($pacing->getTurnTimings($action), $source, $target,
            targetScale: ActionAnimationResolver::getExplicitAnimationScale($action), sourceEffectAnchor: $anchor, actionPose: $pose,
            movementPoses: $movementPoses, travel: $travel,
            movePose: $movementPoses ? $movePose : null, returnPose: $movementPoses ? $returnPose : null,
            projectedRange: isset($target->defaults['rangeTiming']) ? $graphical?->measureActionRange($caster, $targets) : null,
            actionPoseOverride: $actionPoseOverride, flashStep: $flashStep, targetCount: count($targets),
            targetImpactSeconds: $animation->targetImpactSeconds, movement: $animation->movement,
            targetClockFlashStep: $animation->flashStep?->useTargetTimelineClock ? $animation->flashStep : null);

        return new self(
            new BattleCommandPreview($battle, $plan, $caster, $targets, $role,
                $presentation === EffectPresentation::TERMINAL ? null : $catalog, $assetRoot, $presentation, $graphical, $configuration),
            $plan,
            $lane,
            array_map(static fn(array $context): array => ['caster' => $context['caster']->name, 'action' => $context['action']->name, 'lane' => $context['lane']], $found),
            $binding,
            $caster->name,
            array_map(static fn($target): string => $target->name, $targets),
            $targetOptions,
            $targetIndex,
            $plan->phases,
            $anchor,
            intval(($lane === 'source' ? $source : $target)?->defaults['lengthFrames'] ?? 0),
            $graphical,
            $caster,
            $targets,
            $role,
        );
    }

    /**
     * The route each straight caster flight of the command takes at release,
     * as the graphical battle captures it: the caster's pose point at its
     * detach frame, the selected targets' projected bodies and the Engine's
     * {@see \Ichiloto\Engine\Battle\Presentation\BattleStraightShot::planRoute()}. Nothing is drawn.
     *
     * @return list<array{track: string, fallback: ?string, failure: ?string}> Per track of this effect, by its
     *   authored id: the fallback policy the route used (null for direct contact), or why the battle could not plan it.
     */
    public function findStraightFlightRoutes(): array
    {
        if ($this->graphical === null) {
            return [];
        }
        $routes = [];
        foreach ($this->plan->timeline->cueSchedule as $cue) {
            $payload = $cue['payload'] ?? [];
            // The command names each lane's tracks by lane; only this effect's own lane is reported.
            $prefix = $this->lane . '-';
            if ($cue['type'] !== 'commandCapturePosePoint' || ($payload['anchor'] ?? null) !== 'caster'
                || ($payload['route'] ?? null) !== \Ichiloto\Engine\Animations\Timelines\EffectFlightRoute::STRAIGHT->value
                || ! str_starts_with(strval($payload['trackId'] ?? ''), $prefix)) {
                continue;
            }
            // The production playback captures the route when it crosses the cue, exactly as the battle does.
            $playback = new BattleCommandPlayback($this->plan, $this->casterBattler, $this->targetBattlers, $this->role,
                static function (): void {}, static function (): void {});
            $this->graphical->bindCommandPosePoints($playback, false, 0);
            $playback->begin();
            $playback->update(($cue['frame'] + 1) / BattleCommandTimeline::FPS);
            $point = $playback->getDetachedPosePoint($payload['trackId'], $this->casterBattler);
            $routes[] = ['track' => substr($payload['trackId'], strlen($prefix)), 'fallback' => isset($point['path']) ? ($point['fallback'] ?? null)?->value : null,
                'failure' => isset($point['path']) ? null
                    : ($playback->presentationFailure?->getMessage() ?? 'The battle did not capture the flight.')];
        }

        return $routes;
    }

    /**
     * One command frame as the battle draws it, composed with the drawing
     * features asked for and no other. The Engine reads the region budget,
     * canvas groups, group colour treatments, group scales, image rotation,
     * clipped images and qualified indicator paths from the renderer session
     * it composes for, so each is
     * negotiated for this frame only when it is asked for
     * ({@see listNegotiatedCapabilities()}). Without canvas groups an
     * authored whole-field motion leaves the battlefield still; without
     * group scales and the region budget beside them, so does one whose
     * sample holds a scale; without both image rotation and clipped images
     * an authored battler motion leaves its battler where it stands. Each
     * time the frame carries the Engine's diagnostic. The preview uses the
     * caller's support for image flips, alpha flips, tone and bottom fade.
     * The clip capability also governs a captured beam's image clip.
     * Composites are composed
     * unless the caller says its canvas draws none, as the Engine's own
     * preview composes them unless told otherwise; a captured ground span
     * needs them and texture strips both, and without either the frame
     * carries the Engine's diagnostic and no span.
     *
     * A command that draws a captured ground span also carries, first and on
     * every frame, what the Engine says of the span's placement for the troop
     * and targets previewed ({@see findGroundSpanDiagnostics()}), so a
     * placement the Engine cannot span is told before the frame that would
     * draw it. Each diagnostic is given once.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the frame is outside the command.
     */
    public function readFrame(int $frame, bool $reducedMotion, bool $imageRotation = false, bool $coverageDabs = false,
        bool $textureStrip = false, bool $regionBudget = false, bool $canvasGroups = false, bool $clipOpacity = false,
        bool $groupColor = false, bool $indicatorImagePath = false, bool $groupScale = false, bool $compositing = true,
        bool $textureStripClip = false, bool $compositeBudget = false, bool $imageFlip = false,
        bool $imageAlphaFlip = false, bool $imageTone = false, bool $imageBottomFade = false,
        bool $consumerAdmitsCanvasImages = false): array
    {
        $read = fn(): array => $this->preview->getFrameAtIndex($frame, $reducedMotion, $imageRotation, $coverageDabs, $textureStrip,
            $compositing, imageFlips: $imageFlip, maskFlips: $imageAlphaFlip, imageTones: $imageTone, imageClips: $clipOpacity,
            bottomFade: $imageBottomFade)->toArray();
        $negotiated = self::listNegotiatedCapabilities($imageRotation, $regionBudget, $canvasGroups, $clipOpacity, $groupColor,
            $indicatorImagePath, $groupScale, $textureStrip && $textureStripClip, $compositing && $compositeBudget,
            $imageFlip, $imageAlphaFlip, $imageTone, $imageBottomFade);
        $composed = $negotiated === [] && ! $consumerAdmitsCanvasImages ? $read()
            : PresentationSession::runForSession(
                static fn(string $capability): bool => in_array($capability, $negotiated, true),
                $read, $consumerAdmitsCanvasImages,
            );

        return [...$composed, 'diagnostics' => array_values(array_unique([
            ...($reducedMotion ? [] : $this->getOtherTargetTravelDiagnostics()),
            ...$this->findGroundSpanDiagnostics($reducedMotion), ...$composed['diagnostics'],
        ]))];
    }

    /** @return list<string> Route failures in the current formation alongside the selected preview. */
    private function getOtherTargetTravelDiagnostics(): array
    {
        $diagnostics = [];
        foreach ($this->targetOptions as $index => $target) {
            if ($index === $this->targetIndex || !isset($target['travelFailure'])) { continue; }
            $position = $target['position'];
            $label = $position === null ? $target['name']
                : sprintf('%s (%s row, lane %d)', $target['name'], $position['row'], $position['lane']);
            $diagnostics[] = sprintf('Flash step cannot land and return past %s: %s.', $label, $target['travelFailure']);
        }
        return $diagnostics;
    }

    /**
     * What the Engine says of a captured ground span's placement for the troop and targets this preview plays
     * against, at the capture the effect authors, with motion or reduced: the Engine's own inspection
     * ({@see BattleCommandPreview::getGroundSpanDiagnostics()}), which draws nothing and resolves nothing. Empty
     * when the placement can be spanned, and for a command that draws no ground span or plays in the Terminal.
     *
     * @return list<string> The Engine's diagnostics, in its words.
     */
    public function findGroundSpanDiagnostics(bool $reducedMotion): array
    {
        if ($this->graphical === null || ! $this->drawsGroundSpan) {
            return [];
        }

        return $this->groundSpanDiagnostics[(int) $reducedMotion] ??= $this->preview->getGroundSpanDiagnostics($reducedMotion);
    }

    /**
     * The renderer capabilities a frame's session advertises to the Engine: each one only when the caller says
     * its canvas draws it. The Engine composes a group colour treatment only for a session that also has canvas
     * groups and the region budget, a group scale (the scale of a whole-field motion's sample) only for one that
     * also has canvas groups and the region budget, and a qualified indicator path only for one that also has
     * canvas groups, each of which is asked for by its own flag.
     *
     * @return list<string>
     */
    public static function listNegotiatedCapabilities(bool $imageRotation = false, bool $regionBudget = false,
        bool $canvasGroups = false, bool $clipOpacity = false, bool $groupColor = false, bool $indicatorImagePath = false,
        bool $groupScale = false, bool $textureStripClip = false, bool $compositeBudget = false, bool $imageFlip = false,
        bool $imageAlphaFlip = false, bool $imageTone = false, bool $imageBottomFade = false): array
    {
        return array_keys(array_filter([
            RendererSessionConfig::CANVAS_REGION_BUDGET => $regionBudget,
            RendererSessionConfig::CANVAS_COMPOSITE_BUDGET => $compositeBudget,
            RendererSessionConfig::CANVAS_GROUPS => $canvasGroups,
            RendererSessionConfig::CANVAS_GROUP_COLOR => $groupColor,
            RendererSessionConfig::CANVAS_GROUP_SCALE => $groupScale,
            RendererSessionConfig::CANVAS_INDICATOR_IMAGE_PATH => $indicatorImagePath,
            RendererSessionConfig::CANVAS_IMAGE_ROTATION => $imageRotation,
            RendererSessionConfig::CANVAS_CLIP_OPACITY => $clipOpacity,
            RendererSessionConfig::CANVAS_TEXTURE_STRIP_CLIP => $textureStripClip,
            RendererSessionConfig::CANVAS_IMAGE_FLIP => $imageFlip,
            RendererSessionConfig::CANVAS_IMAGE_ALPHA_FLIP => $imageAlphaFlip,
            RendererSessionConfig::CANVAS_IMAGE_TONE => $imageTone,
            RendererSessionConfig::CANVAS_IMAGE_BOTTOM_FADE => $imageBottomFade,
        ]));
    }

    public function getTotalFrames(bool $reducedMotion): int
    {
        return $this->preview->getTotalFrames($reducedMotion);
    }

    public function getPlaybackPhases(bool $reducedMotion): array
    {
        return $this->preview->getPlaybackPhases($reducedMotion);
    }

    /**
     * The command frame that draws one of the effect's own frames, in the lane it plays in, wherever the
     * command anchors that lane; a frame before it maps to its first, one after it to its last.
     */
    public function findCommandFrame(int $authoredFrame, bool $reducedMotion = false): int
    {
        // A frame the battle's pacing leaves no time for is drawn where the nearest earlier one is.
        for ($frame = max(0, min($authoredFrame, $this->laneFrames - 1)); $frame >= 0; $frame--) {
            $command = $this->plan->getCommandFrameForAuthoredFrame($this->lane, $frame);
            if ($command !== null) {
                return $this->preview->getPlaybackFrame($command, $reducedMotion);
            }
        }

        throw new InvalidArgumentException(sprintf('The %s effect draws no frame in this command.', $this->lane));
    }
}
