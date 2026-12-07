<?php

declare(strict_types=1);

use Ichiloto\Editor\Database\BattleArenaFields;
use Ichiloto\Editor\Session\EditorSession;

/**
 * A battle cut-in's stage previewed as the battle draws it: on the battle's
 * canvas over the arena the battle test fights in, its arena backdrop keys
 * and arena lighting read from that arena. Synthetic fixtures and art only.
 */

/**
 * The battle stage project with its arenas as data: the cave, its default,
 * outdoors and drawing the grove on the underground road, both lit, and the
 * cut-in opening on the arena and cutting to its setting's scenery.
 *
 * @param bool $hasDefault Whether the arenas name a default the battle test falls back to.
 */
function arenaStageProject(bool $hasDefault = true): string
{
    $root = battleStageProject();
    $battle = $root . '/assets/Data/Presentation/battle.php';
    file_put_contents($battle, str_replace(
        ["    arenas: ['arena.road' => \$arena('Road', 'Road.png'), 'arena.cave' => \$arena('Cave', 'Cave.png')],\n", "    defaultArena: 'arena.cave',\n"],
        ["    arenas: [],\n", ''], (string) file_get_contents($battle)));
    $lighting = ['ambient' => ['tint' => '#ffffff', 'intensity' => 0.6], 'key' => ['direction' => 225, 'color' => '#ff8040', 'strength' => 0.9]];
    file_put_contents($root . '/assets/Data/Presentation/arenas.php', "<?php\n\nreturn " . var_export([
        ...($hasDefault ? ['default' => 'arena.cave'] : []),
        'arenas' => [
            'arena.cave' => ['name' => 'Cave', 'background' => ['image' => 'Graphics/Battlebacks/Cave.png'], 'setting' => 'outdoor',
                'lighting' => $lighting, 'variants' => ['grove' => 'arena.road']],
            'arena.road' => ['name' => 'Road', 'background' => ['image' => 'Graphics/Battlebacks/Road.png'], 'setting' => 'underground',
                'lighting' => $lighting],
        ],
    ], true) . ";\n");
    foreach (['Battlebacks/Road', 'Effects/Outdoor', 'Effects/Underground', 'Effects/Indoor'] as $image) {
        writeTilesetTestPng($root . '/assets/Graphics/' . $image . '.png', 16, 9);
    }
    $timeline = battleStageCutInSequence();
    $timeline['stage']['arenaBackdrops'] = [
        ['id' => 'opening', 'frame' => 0, 'source' => 'arena'],
        ['id' => 'scenery', 'frame' => 6, 'source' => 'setting', 'assets' => [
            'outdoor' => 'Graphics/Effects/Outdoor.png', 'indoor' => 'Graphics/Effects/Indoor.png', 'underground' => 'Graphics/Effects/Underground.png']],
    ];
    $timeline['stage']['arenaLightingTracks'] = ['striker-art'];
    file_put_contents(battleStagePath($root), "<?php\n\nreturn " . var_export($timeline, true) . ";\n");

    return $root;
}

/** @return array{list<string>, list<string>} The backdrops a stage canvas draws, and the groups its lit tracks are drawn in. */
function readArenaStage(EditorSession $session, int $frame): array
{
    $preview = $session->readCutscenePreview('cutscenes/effect', battleStageIndex($session), $frame, 24, 3);
    expect($preview['stageCanvasError'])->toBeNull();
    $canvas = $preview['stageCanvas'];

    return [array_values(array_filter(array_column($canvas['images'] ?? [], 'asset'),
        static fn(string $asset): bool => ! str_contains($asset, 'striker'))), array_column($canvas['groups'] ?? [], 'id')];
}

it('draws a battle stage on the battle test arena, its setting scenery, then nothing of either once the battle is restored', function () {
    $session = EditorSession::open(arenaStageProject());
    $preview = $session->readCutscenePreview('cutscenes/effect', battleStageIndex($session), 3, 24, 3);

    expect([$preview['stageCanvas']['width'], $preview['stageCanvas']['height']])->toBe([1350, 720])
        ->and(readArenaStage($session, 3)[0])->toBe(['Graphics/Battlebacks/Cave.png'])
        ->and(readArenaStage($session, 7)[0])->toBe(['Graphics/Effects/Outdoor.png'])
        ->and(readArenaStage($session, 11))->toBe([[], []]);
    // The striker takes the arena's light; it is drawn in its own lit group.
    expect(readArenaStage($session, 7)[1])->not->toBe([]);
});

it('resolves the stage arena from the battle test arena and terrain, and redraws as they and the arenas change, unsaved', function () {
    $session = EditorSession::open(arenaStageProject());
    expect(readArenaStage($session, 7)[0])->toBe(['Graphics/Effects/Outdoor.png']);

    // The grove is drawn on the cave's variant, the road, which is underground.
    $session->applyBattleTest(['terrain' => 'grove']);
    expect(readArenaStage($session, 3)[0])->toBe(['Graphics/Battlebacks/Road.png'])
        ->and(readArenaStage($session, 7)[0])->toBe(['Graphics/Effects/Underground.png']);

    $session->applyBattleTest(['arena' => 'arena.road']);
    expect(readArenaStage($session, 3)[0])->toBe(['Graphics/Battlebacks/Road.png']);

    // An unsaved edit to the arena's setting chooses another family plate.
    $setting = array_find($session->readDatabaseRecord(BattleArenaFields::CATEGORY, 1)['rows'],
        static fn(array $row): bool => ($row['key']['field'] ?? null) === 'setting');
    $session->applyDatabaseRecord(BattleArenaFields::CATEGORY, 1, $setting['key'], 'indoor');
    expect(readArenaStage($session, 7)[0])->toBe(['Graphics/Effects/Indoor.png']);

    $session->undo();
    $session->undo();
    $session->undo();
    expect(readArenaStage($session, 3)[0])->toBe(['Graphics/Battlebacks/Cave.png'])
        ->and(readArenaStage($session, 7)[0])->toBe(['Graphics/Effects/Outdoor.png']);
});

it('says what a stage needing an arena lacks when the battle test resolves none, as a battle with no arena has', function () {
    $session = EditorSession::open(arenaStageProject(hasDefault: false));
    $preview = $session->readCutscenePreview('cutscenes/effect', battleStageIndex($session), 3, 24, 3);

    expect($preview['stageCanvas'])->toBeNull()
        ->and($preview['stageCanvasError'])->toContain('requires a resolved battle arena');

    $session->applyBattleTest(['arena' => 'arena.cave']);
    expect(readArenaStage($session, 3)[0])->toBe(['Graphics/Battlebacks/Cave.png']);
});
