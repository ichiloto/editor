<?php

declare(strict_types=1);

use Ichiloto\Editor\Session\EditorSession;

/**
 * An ordinary battle action's staged cut-in, shared by the tests that author
 * and preview it. Synthetic fixtures and art only.
 */

/** A synthetic staged source sequence carrying a battle-only cue, so only battle admits it. */
function battleStageCutInSequence(): array
{
    return [
        'fps' => 12, 'lengthFrames' => 12, 'restFrame' => 5,
        'stage' => [
            'canvas' => ['width' => 160, 'height' => 90], 'startFrame' => 0, 'restoreFrame' => 10,
            'subjects' => [['id' => 'striker', 'position' => ['x' => 80, 'y' => 80], 'size' => ['width' => 40, 'height' => 60],
                'attachments' => [['id' => 'blade', 'x' => 0.75, 'y' => 0.25]]]],
            'camera' => [
                ['id' => 'wide', 'frame' => 0, 'focus' => ['x' => 80, 'y' => 45], 'zoom' => 1],
                ['id' => 'close', 'frame' => 6, 'focus' => ['x' => 90, 'y' => 40], 'zoom' => 1.5, 'easing' => 'smoothstep'],
            ],
            'covers' => [
                ['id' => 'open', 'frame' => 0, 'color' => 'black', 'opacity' => 1],
                ['id' => 'clear', 'frame' => 2, 'color' => 'black', 'opacity' => 0],
                ['id' => 'exit', 'frame' => 11, 'color' => 'white', 'opacity' => 0],
            ],
        ],
        'tracks' => [['id' => 'striker-art', 'type' => 'image', 'anchor' => 'stage',
            'asset' => 'Graphics/Effects/striker.png', 'sheet' => ['columns' => 1, 'rows' => 1],
            'placement' => ['subject' => 'striker', 'attachment' => 'blade'],
            'keyframes' => [['frame' => 1, 'duration' => 9, 'sourceFrame' => 0]]]],
        'cues' => [['id' => 'rumble', 'frame' => 3, 'type' => 'shake', 'payload' => []]],
    ];
}

/**
 * The battle test project whose unarmed attack plays a staged cut-in as its
 * source effect and an ordinary stroke on its target.
 */
function battleStageProject(bool $paired = false, bool $readOnly = false, bool $bound = true): string
{
    $root = summonBattlePreviewProject();
    $timeline = battleStageCutInSequence();
    if ($paired) {
        $timeline = ['presentations' => [
            'terminal' => ['fps' => 6, 'lengthFrames' => 4, 'tracks' => [['id' => 'callout', 'type' => 'text', 'anchor' => 'caster',
                'keyframes' => [['frame' => 0, 'duration' => 4, 'content' => '!!', 'position' => ['x' => 0, 'y' => -1]]]]],
                'cues' => [['id' => 'tap', 'frame' => 1, 'type' => 'playSound', 'payload' => ['sound' => 'tap']]]],
            'graphical' => $timeline,
        ]];
    }
    @mkdir($root . '/assets/Animations/striking-cut-in', 0o777, true);
    $literal = var_export($timeline, true);
    $source = $readOnly ? "\$timeline = {$literal};\nreturn \$timeline;" : "return {$literal};";
    file_put_contents(battleStagePath($root), "<?php\n// Keep the authored cut-in comment.\n{$source}\n");
    @mkdir($root . '/assets/Animations/dusk-slash', 0o777, true);
    file_put_contents($root . '/assets/Animations/dusk-slash/dusk-slash.timeline.php', duskSlashTimeline());
    @mkdir($root . '/assets/Graphics/Effects', 0o777, true);
    writeTilesetTestPng($root . '/assets/Graphics/Effects/striker.png', 12, 16);
    writeTilesetTestPng($root . '/assets/Graphics/Effects/dusk-slash.png', 32, 16);
    file_put_contents($root . '/assets/Data/animations.php', "<?php\n\nreturn " . var_export([
        ['id' => 1, 'name' => 'Striking Cut-in', 'roles' => ['attack', 'attack-unarmed'],
            ...($bound ? ['sourceEffect' => 'striking-cut-in'] : []), 'targetEffect' => 'dusk-slash'],
    ], true) . ";\n");

    return $root;
}

function battleStagePath(string $root): string
{
    return $root . '/assets/Animations/striking-cut-in/striking-cut-in.timeline.php';
}

/** @return int The cut-in's place among the effect records. */
function battleStageIndex(EditorSession $session): int
{
    foreach ($session->listDatabaseRecords('cutscenes/effect')['records'] as $index => $label) {
        if (str_contains(strval($label), 'striking-cut-in')) {
            return $index;
        }
    }
    throw new RuntimeException('No striking-cut-in effect.');
}

/** The rows of one frame of the cut-in, by label. */
function battleStageRows(EditorSession $session, int $index, array $frame = []): array
{
    $rows = [];
    foreach ($session->readDatabaseRecord('cutscenes/effect', $index, $frame)['rows'] as $row) {
        $rows[trim($row['label'])] ??= $row;
    }

    return $rows;
}

/** @return array<string, array<string, mixed>> The stage's backdrop rows by label. */
function arenaBackdropRows(EditorSession $session, int $index): array
{
    return battleStageRows($session, $index, ['stage.arenaBackdrops']);
}

/**
 * The battle stage project with its arenas as data: the cave, its default,
 * outdoors and drawing the grove on the underground road, both lit, and the
 * cut-in opening on the arena and cutting to its setting's scenery.
 *
 * @param bool $hasDefault Whether the arenas name a default the battle test falls back to.
 * @param bool $bound Whether the action animation plays the cut-in in battle; unbound, its stage is its caller's own.
 */
function arenaStageProject(bool $hasDefault = true, bool $bound = true): string
{
    $root = battleStageProject(bound: $bound);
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
