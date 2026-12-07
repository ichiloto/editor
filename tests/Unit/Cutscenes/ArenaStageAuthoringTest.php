<?php

declare(strict_types=1);

use Ichiloto\Editor\Database\ReferenceCatalog;
use Ichiloto\Editor\Session\EditorSession;
use Ichiloto\Editor\Session\SessionRefusal;

/**
 * A battle stage's arena backdrop keys and arena lighting, authored through
 * the record rows the Editors share: kept on the stage clock, their setting
 * images chosen from the project's art, refused by the Engine on save
 * without writing, and undone. Synthetic fixtures and art only.
 */

/** @return array<string, array<string, mixed>> The stage's backdrop rows by label. */
function arenaBackdropRows(EditorSession $session, int $index): array
{
    return battleStageRows($session, $index, ['stage.arenaBackdrops']);
}

/** @return list<array<string, mixed>> The stage's arena backdrop keys as the file holds them. */
function readSavedArenaBackdrops(string $root): array
{
    return (require battleStagePath($root))['stage']['arenaBackdrops'] ?? [];
}

it('adds backdrop keys on the stage clock, keeps them in frame order, and chooses each setting image from the project art', function () {
    $root = arenaStageProject();
    $session = EditorSession::open($root);
    $index = battleStageIndex($session);
    $apply = static fn(string $label, string $value) => $session->applyDatabaseRecord('cutscenes/effect', $index,
        arenaBackdropRows($session, $index)[$label]['key'], $value);

    // An arena key reads no images; a new key starts after the last one.
    expect(arenaBackdropRows($session, $index))->toHaveKeys(['Backdrop key 1 Source', 'Backdrop key 2 Outdoor Image'])
        ->not->toHaveKey('Backdrop key 1 Outdoor Image');
    $session->addDatabaseItem('cutscenes/effect', $index, ['frame' => ['stage.arenaBackdrops']]);
    expect(arenaBackdropRows($session, $index)['Backdrop key 3 Frame']['value'])->toBe('7');
    $apply('Backdrop key 3 Id', 'return');

    // Moved before the scenery on the clock, it takes its place among the keys.
    $apply('Backdrop key 3 Frame', '4');
    expect(array_column($session->describeCutsceneTimeline('cutscenes/effect', $index)['stage']['backdrops'], 'id'))
        ->toBe(['opening', 'return', 'scenery']);

    // A setting key's images come from the shared asset picker's choices and are stored as asset paths.
    expect(array_column($session->listReferences(null, 'png_assets'), 'value'))->toContain('Graphics/Effects/Indoor.png');
    $apply('Backdrop key 2 Source', 'setting');
    $apply('Backdrop key 2 Indoor Image', 'Graphics/Effects/Indoor.png');
    expect($session->saveAll()['failures'])->toBe([])
        ->and(readSavedArenaBackdrops($root)[1])->toBe(['id' => 'return', 'frame' => 4, 'source' => 'setting',
            'assets' => ['indoor' => 'Graphics/Effects/Indoor.png']]);

    // Back to the arena, the key keeps no images.
    $apply('Backdrop key 2 Source', 'arena');
    $session->saveAll();
    expect(readSavedArenaBackdrops($root)[1])->toBe(['id' => 'return', 'frame' => 4, 'source' => 'arena']);

    $session->removeDatabaseItem('cutscenes/effect', $index, arenaBackdropRows($session, $index)['Backdrop key 2 Id']['key']);
    $session->saveAll();
    expect(array_column(readSavedArenaBackdrops($root), 'id'))->toBe(['opening', 'scenery']);
    $session->undo();
    expect(array_column($session->describeCutsceneTimeline('cutscenes/effect', $index)['stage']['backdrops'], 'id'))
        ->toBe(['opening', 'return', 'scenery']);
});

it('chooses the stage image tracks that take the arena light from the sequence\'s own stage tracks', function () {
    $root = arenaStageProject();
    $session = EditorSession::open($root);
    $index = battleStageIndex($session);
    $row = battleStageRows($session, $index)['Stage Arena Lighting Tracks'];
    $record = ['category' => 'cutscenes/effect', 'index' => $index];

    expect($row['value'])->toBe('striker-art')
        ->and(array_column($session->listReferences(null, ReferenceCatalog::STAGE_IMAGE_TRACKS, $record), 'value'))->toBe(['striker-art']);
    $session->applyDatabaseRecord('cutscenes/effect', $index, $row['key'], '');
    $session->saveAll();
    expect(require battleStagePath($root))->not->toHaveKey('stage.arenaLightingTracks')
        ->and((require battleStagePath($root))['stage'])->not->toHaveKey('arenaLightingTracks');
    $session->undo();
    expect(battleStageRows($session, $index)['Stage Arena Lighting Tracks']['value'])->toBe('striker-art');
});

it('refuses on save, without writing, the arena stage data the Engine refuses, and undoes the edit', function (string $label, string $value, string $reason) {
    $root = arenaStageProject();
    $session = EditorSession::open($root);
    $index = battleStageIndex($session);
    $rows = $label === 'Stage Arena Lighting Tracks' ? battleStageRows($session, $index) : arenaBackdropRows($session, $index);
    $before = file_get_contents(battleStagePath($root));

    $session->applyDatabaseRecord('cutscenes/effect', $index, $rows[$label]['key'], $value);
    try {
        $refusal = implode(' ', array_map('json_encode', $session->saveAll()['failures']));
    } catch (SessionRefusal $failure) {
        $refusal = $failure->getMessage();
    }
    expect($refusal)->toContain($reason)
        ->and(file_get_contents(battleStagePath($root)))->toBe($before);
    $session->undo();
    expect($session->saveAll()['failures'])->toBe([]);
})->with([
    'a first key off the start frame' => ['Backdrop key 1 Frame', '1', 'starting on the first active stage frame'],
    'a setting key with no images' => ['Backdrop key 1 Source', 'setting', 'source setting with assets'],
    'a lit track that is not a stage image' => ['Stage Arena Lighting Tracks', 'striker-art,rumble', 'requires a stage image track'],
]);
