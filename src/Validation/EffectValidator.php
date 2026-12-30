<?php

declare(strict_types=1);

namespace Ichiloto\Editor\Validation;

use Ichiloto\Editor\Cutscenes\CutsceneAsset;
use Ichiloto\Editor\Cutscenes\CutsceneType;
use Ichiloto\Editor\Database\BattleConditionEffectFields;
use Ichiloto\Editor\Database\BattleConditionGroup;
use Ichiloto\Editor\Database\ProjectCatalogs;
use Ichiloto\Editor\ProjectConfig;
use Ichiloto\Editor\ProjectWorkspace;
use Ichiloto\Editor\Database\ReferenceCatalog;
use Ichiloto\Editor\Events\ScriptCommandUses;
use Ichiloto\Editor\Progression\TutorialFields;
use Ichiloto\Engine\Animations\Field\FieldEffectManager;
use Ichiloto\Engine\Animations\SourceEffectAnchor;
use Ichiloto\Engine\Battle\BattleTurnTimings;
use Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline;
use Ichiloto\Engine\Animations\Field\FieldPresentationCatalog;
use Ichiloto\Engine\Animations\Timelines\EffectPresentation;
use Ichiloto\Engine\Animations\Timelines\EffectTimelineLibrary;
use Ichiloto\Engine\Cutscenes\Presentation\PartyStageSelection;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandReference;
use Ichiloto\Engine\Progression\TutorialCatalog;
use Ichiloto\Engine\Rendering\Tilesets\Tileset;
use Throwable;

/**
 * Checks every effect timeline the project uses, as the Engine plays it for
 * each consumer: battle animations' source and target effects in battle;
 * the field presentation's cue and action prompt effects, maps' field
 * effects and tileset pieces' effects on the field; inns' rest stages as a
 * stage of their own; the effects battle conditions play, by the Engine's
 * rule for their group, as the editor holds them, unsaved edits included. Battle and field effects are compiled for both the
 * terminal and the graphical presentation, so a sequence that only one
 * renderer would refuse is still found; graphical stages use stage admission,
 * while a paired Terminal sequence retains its own cues and tracks.
 */
final class EffectValidator
{
    private const string FIELD_PRESENTATION = 'assets/Data/Presentation/field.php';

    /** The use context of an effect a battle condition group binds, followed by the group ({@see findUses()}). */
    public const string CONDITION_CONTEXT = 'condition:';

    /** @return Issue[] */
    public function validate(ProjectWorkspace $workspace): array
    {
        $issues = [];
        $uses = self::findUses($workspace, $issues);
        $catalogs = $workspace->catalogs;
        ksort($uses);

        foreach ($uses as $effect => $contexts) {
            foreach ($contexts as $context => $places) {
                if (str_starts_with($context, self::CONDITION_CONTEXT)) {
                    $group = BattleConditionGroup::from(substr($context, strlen(self::CONDITION_CONTEXT)));
                    array_push($issues, ...self::checkConditionEffect($catalogs, $group, $effect, $places));
                    continue;
                }
                if ($context === 'stage') {
                    try {
                        $catalogs->loadEffectTimeline($effect, forStage: true);
                        $asset = $workspace->cutscenes?->find(CutsceneType::EFFECT, $effect)
                            ?? throw new \RuntimeException('The effect timeline could not be read.');
                        $asset->compileEffect(EffectPresentation::TERMINAL, false, forStage: true);
                    } catch (Throwable $failure) {
                        $issues[] = Issue::error($places[0], sprintf('Effect %s cannot be played as a stage: %s', $effect, $failure->getMessage()),
                            sprintf('Fix assets/Animations/%s, or choose a stage timeline. Until then its consumer cannot show the stage.%s', $effect,
                                count($places) > 1 ? sprintf(' Also used by %d more.', count($places) - 1) : ''));
                    }
                    continue;
                }
                foreach (EffectPresentation::cases() as $presentation) {
                    try {
                        $catalogs->loadEffectTimeline($effect, $context === 'battle', $presentation);
                    } catch (Throwable $failure) {
                        $issues[] = Issue::error($places[0], sprintf('Effect %s cannot be played in %s for the %s presentation: %s',
                            $effect, $context, $presentation->value, $failure->getMessage()),
                            sprintf('Fix assets/Animations/%s. Until then that presentation keeps its fallback.%s', $effect,
                                count($places) > 1 ? sprintf(' Also used by %d more.', count($places) - 1) : ''));
                    }
                }
            }
        }

        return [...$issues, ...self::checkSourceEffectAnchors($workspace), ...self::checkTargetImpactOwners($workspace),
            ...self::checkConditionBindings($workspace)];
    }

    /**
     * Checks an effect a battle condition group binds, by the Engine's rule for the group in each presentation.
     *
     * @param list<string> $places The bindings that name it.
     * @return Issue[]
     */
    private static function checkConditionEffect(ProjectCatalogs $catalogs, BattleConditionGroup $group, string $effect, array $places): array
    {
        $also = count($places) > 1 ? sprintf(' Also used by %d more.', count($places) - 1) : '';
        $fallback = $group->isLooping() ? 'the condition shows only its badge' : 'the interception shows the ordinary miss';

        return array_map(static fn(array $failure): Issue => Issue::error($places[0], $failure['message'],
            sprintf('Fix assets/Animations/%s, or choose another effect. Until then %s.%s', $effect, $fallback, $also)),
            BattleConditionEffectFields::findTimelineFailures($group, $effect,
                static fn(string $id, EffectPresentation $presentation): mixed => $catalogs->loadConditionTimeline($id, $presentation, $group)));
    }

    /**
     * Checks each battle condition group as the Engine's binding boundary reads it, and that each state binding
     * names a state the project defines: a binding to a renamed or deleted state never plays.
     *
     * @return Issue[]
     */
    private static function checkConditionBindings(ProjectWorkspace $workspace): array
    {
        $states = new ReferenceCatalog($workspace)->valuesFor('states');
        $issues = [];
        foreach (BattleConditionGroup::cases() as $group) {
            $bindings = $workspace->config?->getRecord($group->getConfigPath())->get('value');
            try {
                BattleConditionEffectFields::assertShape($group, $bindings, $workspace->catalogs->getAssetRoot());
            } catch (Throwable $failure) {
                $issues[] = Issue::error('config.php: ' . $group->getConfigPath(), 'Its battle condition effects are invalid: ' . $failure->getMessage(),
                    'Choose each binding from the pickers in Configuration. Until then none of the group\'s effects play.');
                continue;
            }
            if ($group === BattleConditionGroup::STAT_STAGES) { continue; }
            foreach ((array) $bindings as $state => $effect) {
                if (! in_array((string) $state, $states, true)) {
                    $issues[] = Issue::error($group->describeBinding((string) $state, null), sprintf('Its effect %s is bound to state %s, which the project does not define.',
                        strval($effect), $state), 'Choose a project state for the binding, or remove it. Until then the binding plays nothing.');
                }
            }
        }

        return $issues;
    }

    /**
     * Checks each animation whose caster effect starts at the target phase, as the Engine's graphical battle
     * plans it: the caster effect then overlaps the target, on battlefield tracks, so a source cinematic stage,
     * which needs its own sequential phase, is refused with the Engine's own reason. An effect that does not
     * compile at all is reported with its other battle uses.
     *
     * @return Issue[]
     */
    private static function checkSourceEffectAnchors(ProjectWorkspace $workspace): array
    {
        $issues = [];
        foreach ($workspace->getRecordDatabase('animations')?->getRecords() ?? [] as $animation) {
            $effect = $animation->get('sourceEffect');
            if ($animation->get('sourceEffectAnchor') !== SourceEffectAnchor::TARGET->value || ! is_string($effect) || $effect === '') {
                continue;
            }
            try {
                $source = $workspace->catalogs->loadEffectTimeline($effect, true, EffectPresentation::GRAPHICAL);
            } catch (Throwable) {
                continue;
            }
            try {
                new BattleCommandTimeline(BattleTurnTimings::fromTotalDuration(1.0), $source, sourceEffectAnchor: SourceEffectAnchor::TARGET);
            } catch (\InvalidArgumentException $refusal) {
                $issues[] = Issue::error(sprintf('assets/Data/animations.php: %s sourceEffectAnchor', strval($animation->get('name'))),
                    sprintf('Its caster effect %s cannot start at the target phase: %s', $effect, $refusal->getMessage()),
                    'Start it in its own phase (source), or choose a caster effect played on battlefield tracks.');
            }
        }

        return $issues;
    }

    /** @return Issue[] */
    private static function checkTargetImpactOwners(ProjectWorkspace $workspace): array
    {
        $issues = [];
        foreach ($workspace->getRecordDatabase('animations')?->getRecords() ?? [] as $animation) {
            $effect = $animation->get('targetEffect');
            if ($animation->get('targetImpactSeconds') === null || !is_string($effect) || $effect === '') {
                continue;
            }
            foreach (EffectPresentation::cases() as $presentation) {
                try {
                    $target = $workspace->catalogs->loadEffectTimeline($effect, true, $presentation);
                } catch (Throwable) {
                    continue; // The primary effect check reports unreadable sources.
                }
                try {
                    BattleCommandTimeline::assertSharedTargetImpactOwner($target);
                } catch (\InvalidArgumentException $refusal) {
                    $issues[] = Issue::error(sprintf('assets/Data/animations.php: %s targetImpactSeconds', strval($animation->get('name'))),
                        sprintf('The target effect %s also owns combat resolution for the %s presentation.', $effect, $presentation->value),
                        $refusal->getMessage());
                }
            }
        }

        return $issues;
    }

    /**
     * Checks an effect a `field_animation` command plays and waits for, as
     * the Engine plays it on the field for each presentation: it must load,
     * and it must play once, since loops belong to a map's own effects.
     *
     * @param ProjectCatalogs $catalogs The project's catalogues, whose timelines are as the workspace holds them.
     * @param string $effect The effect's stable id.
     * @param string $where Where the command is.
     * @return Issue[]
     */
    public static function checkOneShotFieldEffect(ProjectCatalogs $catalogs, string $effect, string $where): array
    {
        $issues = [];

        foreach (EffectPresentation::cases() as $presentation) {
            try {
                $timeline = $catalogs->loadEffectTimeline($effect, false, $presentation);
            } catch (Throwable $failure) {
                $issues[] = Issue::error($where, sprintf('Its effect %s cannot be played on the field for the %s presentation: %s',
                    $effect, $presentation->value, $failure->getMessage()),
                    sprintf('Fix assets/Animations/%s. The runtime stops the script at this command.', $effect));
                continue;
            }

            if ($timeline->defaults['playback']['loop'] ?? false) {
                $issues[] = Issue::error($where, sprintf('Its effect %s loops in the %s presentation, and a field_animation waits for its effect to end.',
                    $effect, $presentation->value),
                    'Play a looping effect from the map\'s field effects instead, or give this timeline once playback.');
            }
        }

        return $issues;
    }

    /**
     * Returns where the project plays each effect, by context: battle
     * animations' source and target effects in battle; the field
     * presentation's cues and action prompt, maps' field effects and tileset
     * pieces' effects on the field; the stages played on their own (rest
     * stages, field stage commands and the Records Guide's tutorial
     * demonstrations); and the effects battle conditions play, by group.
     *
     * @param Issue[] $issues Receives what could not be read.
     * @return array<string, array{battle?: list<string>, field?: list<string>, stage?: list<string>, 'condition:states'?: list<string>, 'condition:statStages'?: list<string>, 'condition:interceptions'?: list<string>}>
     */
    public static function findUses(ProjectWorkspace $workspace, array &$issues = []): array
    {
        $uses = [];
        $use = static function (string $effect, bool $battle, string $where) use (&$uses): void {
            $uses[$effect][$battle ? 'battle' : 'field'][] = $where;
        };

        foreach (self::findBattleUses($workspace) as $effect => $places) {
            $uses[$effect]['battle'] = $places;
        }

        foreach (self::findStageUses($workspace, $issues) as $effect => $places) {
            $uses[$effect]['stage'] = $places;
        }

        // Malformed bindings name no effect here; checkConditionBindings() reports them.
        foreach (BattleConditionGroup::cases() as $group) {
            foreach ($group->listBindings($workspace->config?->getRecord($group->getConfigPath())->get('value')) as $binding) {
                if (is_string($binding['effect']) && preg_match(EffectTimelineLibrary::ID_PATTERN, $binding['effect']) === 1) {
                    $uses[$binding['effect']][self::CONDITION_CONTEXT . $group->value][] = $group->describeBinding($binding['subject'], $binding['role']);
                }
            }
        }

        try {
            $catalog = new ReferenceCatalog($workspace)->getFieldPresentationCatalog();

            foreach ($catalog->cues as $color => $cue) {
                $use($cue['effect'], false, sprintf('%s: %s cue', self::FIELD_PRESENTATION, $color));
            }

            if ($catalog->actionPrompt !== null) {
                $use($catalog->actionPrompt, false, self::FIELD_PRESENTATION . ': action prompt');
            }
        } catch (Throwable $failure) {
            $issues[] = Issue::error(self::FIELD_PRESENTATION, 'The field presentation could not be read: ' . $failure->getMessage(),
                'Until this is fixed, cues and the action prompt show their terminal glyphs.');
        }

        foreach ($workspace->maps as $map) {
            try {
                foreach (FieldEffectManager::readDeclarations($map->getEditableData()['fieldEffects'] ?? null) as $declaration) {
                    $use($declaration['effect'], false, sprintf('%s field effect %s', $map->mapId, $declaration['id']));
                }
            } catch (Throwable $failure) {
                $issues[] = new Issue(Severity::ERROR, $map->mapId, 'Its fieldEffects cannot be read: ' . $failure->getMessage(),
                    'Until this is fixed, the map shows none of its field effects; gameplay is unchanged.', map: $map->mapId);
            }
        }

        $catalogs = $workspace->catalogs;
        foreach ($catalogs->listTilesetIds() as $id) {
            try {
                $tileset = $catalogs->loadTileset($id);
            } catch (Throwable) {
                continue; // Map graphics validation reports an unreadable tileset.
            }

            foreach ($tileset->pieces as $piece) {
                if ($piece->effect !== null) {
                    $use($piece->effect, false, sprintf('assets/%s/%s.php piece %s', Tileset::DIRECTORY, $id, $piece->id));
                }
            }
        }

        return $uses;
    }

    /**
     * Returns where battle plays each effect: the battle animations that
     * bind it as their source or target effect, which is also how battle
     * selects an ordinary action's staged cut-in and its impact.
     *
     * @return array<string, list<string>> Effect id to the animation fields that bind it.
     */
    public static function findBattleUses(ProjectWorkspace $workspace): array
    {
        $uses = [];
        foreach ($workspace->getRecordDatabase('animations')?->getRecords() ?? [] as $animation) {
            foreach (['sourceEffect', 'targetEffect'] as $field) {
                $effect = $animation->get($field);
                if (is_string($effect) && $effect !== '') {
                    $uses[$effect][] = sprintf('assets/Data/animations.php: %s %s', strval($animation->get('name')), $field);
                }
            }
        }

        return $uses;
    }

    /**
     * Returns where each timeline played as a stage of its own is named: as
     * InnOffer reads rest stages, a Sleep event's data, an `inn` command at
     * any depth of a map event, event script or cinematic, and config's
     * graphics.inn.presentation for an inn naming none; every other script
     * command field naming a stage timeline; and each tutorial's Records
     * Guide demonstration.
     *
     * @param Issue[] $issues
     * @param-out Issue[] $issues
     * @return array<string, list<string>> Timeline id to where it is named.
     */
    private static function findStageUses(ProjectWorkspace $workspace, array &$issues): array
    {
        $uses = [];
        $actors = new ReferenceCatalog($workspace)->valuesFor('actor_ids');
        $name = static function (mixed $presentation, string $where) use (&$uses, &$issues, $actors): void {
            if (is_string($presentation) && trim($presentation) !== '') {
                $uses[trim($presentation)][] = $where;
            } elseif (is_array($presentation) || $presentation instanceof PartyStageSelection) {
                try {
                    $selection = $presentation instanceof PartyStageSelection ? $presentation : PartyStageSelection::fromArray($presentation);
                    $bindings = $selection->toArray();
                    $subjects = array_keys($bindings['leaders']);
                    foreach ($bindings['parties'] as $binding) { $subjects = [...$subjects, ...$binding['actors']]; }
                    foreach (array_unique(array_map('strval', $subjects)) as $actor) {
                        if (! in_array($actor, $actors, true)) {
                            $issues[] = Issue::error($where, sprintf('Its rest presentation names unknown actor identity %s.', $actor),
                                'Choose a stable project actor identity; do not use a display name or guessed guest.');
                        }
                    }
                    foreach ($selection->getTimelineIds() as $timeline) {
                        $uses[$timeline][] = $where;
                    }
                } catch (Throwable $failure) {
                    $issues[] = Issue::error($where, 'Its rest presentation is invalid: ' . $failure->getMessage(),
                        'Choose explicit leader or party treatment and valid bindings; no implicit fallback is used.');
                }
            }
        };

        foreach ($workspace->maps as $map) {
            foreach ((array) ($map->getEditableData()['events'] ?? []) as $marker => $definition) {
                if (is_array($definition) && str_ends_with(strval($definition['class'] ?? ''), 'SleepEventTrigger')) {
                    $name(((array) ($definition['data'] ?? []))['presentation'] ?? null, sprintf('map %s event %s', $map->mapId, strval($marker)));
                }
            }
        }

        $commands = $workspace->getScriptCommandCatalog();
        ScriptCommandUses::visitCommands($workspace, $workspace->cutscenes?->assets(CutsceneType::CINEMATIC) ?? [], null,
            static function (array $command, string $where) use ($name, $commands): void {
                $definition = is_string($command['type'] ?? null) ? $commands->findDefinition($command['type']) : null;
                foreach ($definition?->fields ?? [] as $field) {
                    if ($field->reference !== ScriptCommandReference::STAGE_TIMELINE) { continue; }
                    $value = $command;
                    foreach (explode('.', $field->key) as $segment) { $value = is_array($value) ? ($value[$segment] ?? null) : null; }
                    $name($value, $where);
                }
            });
        $name($workspace->config?->getRecord(ProjectConfig::INN_PRESENTATION)->get('value'), 'config.php: ' . ProjectConfig::INN_PRESENTATION);
        // The Records Guide plays a tutorial's demonstration as a stage of its own.
        foreach ($workspace->getRecordDatabase(TutorialFields::CATEGORY)?->getRecords() ?? [] as $tutorial) {
            $name($tutorial->get('demo'), sprintf('assets/%s: tutorial %s Demonstration', TutorialCatalog::FILE, strval($tutorial->get('id'))));
        }

        return array_map(static fn(array $places): array => array_values(array_unique($places)), $uses);
    }

    /**
     * Returns the scripts whose `field_animation` commands play each effect:
     * map events, event scripts and cinematics, at any depth of branches,
     * lanes and choices, since the command is the same wherever it is
     * nested. What cannot be read names nothing here; validation reports it.
     *
     * @param iterable<CutsceneAsset> $cinematics The project's cinematics, as the editor holds them.
     * @return array<string, list<string>> Effect id to the scripts that play it.
     */
    public static function findScriptUses(ProjectWorkspace $workspace, iterable $cinematics): array
    {
        $uses = [];
        self::visitFieldAnimations($workspace, $cinematics, static function (array $command, string $where) use (&$uses): void {
            if (is_string($command['effect'] ?? null) && $command['effect'] !== '') {
                $uses[$command['effect']][] = $where;
            }
        });

        return array_map(static fn(array $places): array => array_values(array_unique($places)), $uses);
    }

    /**
     * Visits every `field_animation` command a script plays: map events,
     * event scripts and cinematics, at any depth of branches, lanes and
     * choices, since the command is the same wherever it is nested. What
     * cannot be read is not visited; validation reports it.
     *
     * @param iterable<CutsceneAsset> $cinematics The project's cinematics, as the editor holds them.
     * @param \Closure(array<array-key, mixed>, string): void $visit Given the command and where it is.
     */
    public static function visitFieldAnimations(ProjectWorkspace $workspace, iterable $cinematics, \Closure $visit): void
    {
        ScriptCommandUses::visitCommands($workspace, $cinematics, 'field_animation', $visit);
    }
}
