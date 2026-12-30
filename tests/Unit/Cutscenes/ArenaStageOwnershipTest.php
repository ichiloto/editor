<?php

declare(strict_types=1);

use Ichiloto\Editor\Database\ReferenceCatalog;
use Ichiloto\Editor\ProjectWorkspace;
use Ichiloto\Editor\Session\EditorSession;
use Ichiloto\Editor\Validation\EffectValidator;
use Ichiloto\Engine\Progression\TutorialCatalog;

/**
 * The arena's backdrops and light belong to battle: a stage battle plays
 * offers them, a stage its caller owns offers only those it already holds,
 * so they can be removed, and the Engine's refusal of them on a standalone
 * stage reaches the author at the consumer. Synthetic fixtures and art only.
 */

/**
 * The arena cut-in played by nothing in battle, with no battle-only cue, so
 * that only its arena data keeps a standalone stage from playing it, and a
 * tutorial whose Records Guide demonstration it is.
 */
function standaloneArenaStageProject(): string
{
    $root = arenaStageProject(bound: false);
    $timeline = require battleStagePath($root);
    $timeline['cues'] = [];
    file_put_contents(battleStagePath($root), "<?php\n\nreturn " . var_export($timeline, true) . ";\n");
    $step = ['target' => ['screen' => 'main-menu', 'view' => 'commands', 'id' => 'summons'], 'action' => 'confirm', 'until' => ['type' => 'switch', 'name' => 'test_done']];
    file_put_contents($root . '/assets/' . TutorialCatalog::FILE, '<?php return ' . var_export([
        ['id' => 'test.demo', 'category' => 'synthetic', 'title' => 'Demo', 'start' => 'script', 'steps' => [$step], 'replay' => 'demo', 'demo' => 'striking-cut-in'],
    ], true) . ';');

    return $root;
}

/** @return list<string> What validation says of the cut-in played as a stage of its own. */
function readStandaloneStageIssues(string $root): array
{
    return array_values(array_map(static fn($issue): string => $issue->where . ': ' . $issue->message, array_filter(
        new EffectValidator()->validate(ProjectWorkspace::fromProject($root)),
        static fn($issue): bool => str_contains($issue->message, 'cannot be played as a stage'))));
}

it('offers the arena\'s backdrops and light on a stage battle plays, and none on a stage its caller owns', function () {
    $session = EditorSession::open(arenaStageProject());
    $index = battleStageIndex($session);
    expect(battleStageRows($session, $index))->toHaveKeys(['Stage Arena Lighting Tracks', 'Stage Arena Backdrops'])
        ->and($session->describeCutsceneTimeline('cutscenes/effect', $index)['stage']['backdrops'])->toHaveCount(2);

    $session = EditorSession::open(battleStageProject(bound: false));
    $index = battleStageIndex($session);
    expect(battleStageRows($session, $index))->toHaveKey('Stage Canvas')
        ->not->toHaveKeys(['Stage Arena Lighting Tracks', 'Stage Arena Backdrops'])
        ->and($session->describeCutsceneTimeline('cutscenes/effect', $index)['stage']['backdrops'])->toBeNull();
});

it('reports a standalone stage holding the arena\'s data at its Records Guide demonstration, and lets the author remove it', function () {
    $root = standaloneArenaStageProject();
    expect(readStandaloneStageIssues($root))->toBe([
        'assets/Data/tutorials.php: tutorial test.demo Demonstration: Effect striking-cut-in cannot be played as a stage: '
            . 'Cinematic arena backdrops and lighting require a battle stage.',
    ]);

    // Held by a stage its caller owns, the data stays in view so it can be removed; then it is no longer offered.
    $session = EditorSession::open($root);
    $index = battleStageIndex($session);
    expect(battleStageRows($session, $index))->toHaveKeys(['Stage Arena Lighting Tracks', 'Stage Arena Backdrops']);
    $session->applyDatabaseRecord('cutscenes/effect', $index, battleStageRows($session, $index)['Stage Arena Lighting Tracks']['key'], '');
    $session->removeDatabaseItem('cutscenes/effect', $index, arenaBackdropRows($session, $index)['Backdrop key 1 Id']['key']);
    $session->removeDatabaseItem('cutscenes/effect', $index, arenaBackdropRows($session, $index)['Backdrop key 1 Id']['key']);
    expect(battleStageRows($session, $index))->not->toHaveKeys(['Stage Arena Lighting Tracks', 'Stage Arena Backdrops'])
        ->and($session->describeCutsceneTimeline('cutscenes/effect', $index)['stage']['backdrops'])->toBeNull()
        ->and($session->saveAll()['failures'])->toBe([])
        ->and(readStandaloneStageIssues($root))->toBe([]);
});

it('offers for arena lighting only the tracks the Engine lights: graphical stage image tracks', function () {
    $root = arenaStageProject();
    $timeline = require battleStagePath($root);
    $timeline['tracks'][] = [...$timeline['tracks'][0], 'id' => 'terminal-art', 'presentation' => 'terminal'];
    $timeline['tracks'][] = [...$timeline['tracks'][0], 'id' => 'graphical-art', 'presentation' => 'graphical'];
    file_put_contents(battleStagePath($root), "<?php\n\nreturn " . var_export($timeline, true) . ";\n");
    $session = EditorSession::open($root);
    $record = ['category' => 'cutscenes/effect', 'index' => battleStageIndex($session)];

    expect(array_column($session->listReferences(null, ReferenceCatalog::STAGE_IMAGE_TRACKS, $record), 'value'))
        ->toBe(['striker-art', 'graphical-art']);
});
