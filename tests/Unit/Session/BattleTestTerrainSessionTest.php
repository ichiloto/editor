<?php

declare(strict_types=1);

use Ichiloto\Editor\ProjectWorkspace;
use Ichiloto\Editor\Session\EditorSession;
use Ichiloto\Editor\Session\SessionHost;
use Ichiloto\Editor\Session\SessionRefusal;
use Ichiloto\Editor\Validation\BattleTestValidator;
use Ichiloto\Engine\Scenes\Arena\ProjectBattleTest;

/**
 * The encounter terrain a battle test is drawn for: chosen beside its arena
 * in the shared preset, from the encounter terrains the project's tilesets
 * meet, and drawn on the arena's variant for it by the battle previews as by
 * the battle test itself. Synthetic fixtures only.
 */

/**
 * Gives a battle formation project a tileset whose kinds meet the meadow and
 * grove encounter terrains, and moves its arenas to data with the cave, its
 * default, drawing the grove on the road.
 */
function useBattleTestTerrains(string $root): string
{
    writeTestTileset($root);
    $tileset = $root . '/assets/Data/Tilesets/home.php';
    $data = require $tileset;
    $data['kinds'] = [
        'meadow' => ['name' => 'Meadow', 'layer' => 'terrain', 'glyph' => '<fg=green>.</>', 'art' => ['layer' => 'floor', 'tile' => 2816],
            'passage' => 'walk', 'encounters' => 'meadow', 'atlas' => 'ground'],
        'grove' => ['name' => 'Grove', 'layer' => 'terrain', 'glyph' => '<fg=green>♣</>', 'ground' => 'meadow',
            'art' => ['layer' => 'canopy', 'tile' => 2912], 'passage' => 'walk', 'encounters' => 'grove', 'atlas' => 'vegetation'],
    ];
    file_put_contents($tileset, "<?php\n\nreturn " . var_export($data, true) . ";\n");

    $battle = $root . '/assets/Data/Presentation/battle.php';
    file_put_contents($battle, str_replace(
        ["    arenas: ['arena.road' => \$arena('Road', 'Road.png'), 'arena.cave' => \$arena('Cave', 'Cave.png')],\n", "    defaultArena: 'arena.cave',\n"],
        ["    arenas: [],\n", ''], (string) file_get_contents($battle)));
    file_put_contents($root . '/assets/Data/Presentation/arenas.php', "<?php\n\nreturn " . var_export([
        'default' => 'arena.cave',
        'arenas' => [
            'arena.road' => ['name' => 'Road', 'background' => ['image' => 'Graphics/Battlebacks/Road.png']],
            'arena.cave' => ['name' => 'Cave', 'background' => ['image' => 'Graphics/Battlebacks/Cave.png'], 'variants' => ['grove' => 'arena.road']],
        ],
    ], true) . ";\n");
    writeTilesetTestPng($root . '/assets/Graphics/Battlebacks/Road.png', 8, 8);

    return $root;
}

/** @return list<string> The arena backgrounds a battle preview frame draws. */
function findPreviewArenaAssets(array $frame): array
{
    return array_values(array_filter(array_column($frame['canvas']['images'] ?? [], 'asset'),
        static fn(string $asset): bool => str_starts_with($asset, 'Graphics/Battlebacks/')));
}

/** @return mixed The battle test as the saved system data holds it. */
function readSavedBattleTest(string $root): mixed
{
    $system = require $root . '/assets/Data/system.php';

    return $system[0][ProjectBattleTest::SYSTEM_KEY] ?? $system[ProjectBattleTest::SYSTEM_KEY] ?? null;
}

it('offers the project\'s encounter terrains and keeps the chosen one beside the arena through save, undo and reopening', function () {
    $root = useBattleTestTerrains(battleTestProject());
    $file = $root . '/assets/Data/system.php';
    $before = (string) file_get_contents($file);
    $session = EditorSession::open($root);
    $empty = $session->describeBattleTest();

    expect($empty['terrains'])->toBe(['meadow', 'grove'])
        ->and($empty['terrain'])->toBeNull();

    foreach ([[], ['members' => [['actor' => 'Kaelion', 'level' => 3]]]] as $party) {
        $entry = ['troop' => 'Pair', ...$party, 'arena' => 'arena.cave', 'terrain' => 'grove'];
        $view = $session->applyBattleTest($entry);
        expect($view['terrain'])->toBe('grove')
            ->and($view['arena'])->toBe('arena.cave')
            ->and($view['issue'])->toBeNull();

        $session->saveDatabase('system');
        expect(readSavedBattleTest($root))->toEqual($entry)
            ->and(EditorSession::open($root)->describeBattleTest()['terrain'])->toBe('grove');

        // Clearing the terrain keeps the arena: the battle is drawn on the arena's own background.
        $cleared = $session->applyBattleTest(array_diff_key($entry, ['terrain' => true]));
        expect($cleared['terrain'])->toBeNull()->and($cleared['arena'])->toBe('arena.cave');
        $session->undo();
        expect($session->describeBattleTest()['terrain'])->toBe('grove');

        $session->undo();
        $session->saveDatabase('system');
        expect(file_get_contents($file))->toBe($before);
    }
});

it('keeps the terminal editor\'s one-line battle test row, reading a terrain written there the Engine\'s way', function () {
    $root = useBattleTestTerrains(battleTestProject());
    $session = EditorSession::open($root);
    $row = static fn(): array => array_find($session->readDatabaseRecord('system', 0)['rows'],
        static fn(array $row): bool => ($row['key']['field'] ?? null) === ProjectBattleTest::SYSTEM_KEY);

    $session->applyDatabaseRecord('system', 0, $row()['key'], '{"troop":"Pair","terrain":"meadow"}');
    expect($row()['value'])->toBe('{"troop":"Pair","terrain":"meadow"}')
        ->and($session->describeBattleTest()['terrain'])->toBe('meadow');

    expect(fn() => $session->applyDatabaseRecord('system', 0, $row()['key'], '{"terrain":"Deep Woods"}'))
        ->toThrow(SessionRefusal::class, 'terrain')
        ->and($row()['value'])->toBe('{"troop":"Pair","terrain":"meadow"}');
});

it('refuses a terrain the Engine would not read, and warns of one no tileset meets as of an unknown arena', function () {
    $root = useBattleTestTerrains(battleTestProject());
    $session = EditorSession::open($root);

    expect(fn() => $session->applyBattleTest(['terrain' => 'Deep Woods']))->toThrow(SessionRefusal::class, 'terrain')
        ->and($session->listUnsavedChanges())->toBe([]);

    $validate = static fn(): array => array_map(static fn($issue): string => $issue->message,
        new BattleTestValidator()->validate(ProjectWorkspace::fromProject($root)));
    $session->applyBattleTest(['troop' => 'Pair', 'members' => [['actor' => 'Kaelion', 'level' => 3]], 'terrain' => 'tundra']);
    $session->saveDatabase('system');
    expect($validate())->toBe(['The battle test terrain tundra is not an encounter terrain the project\'s tilesets meet.']);

    $session->applyBattleTest(['troop' => 'Pair', 'terrain' => 'grove']);
    $session->saveDatabase('system');
    expect($validate())->toBe([]);
});

it('draws the summon and effect previews on the arena\'s variant for the battle test\'s terrain, as the battle test does', function () {
    $session = EditorSession::open(useBattleTestTerrains(effectBattlePreviewProject()));
    $effect = findEffectIndex($session, 'dusk-slash');
    $previews = static fn(): array => [...findPreviewArenaAssets($session->readSummonBattlePreview(0, 0)),
        ...findPreviewArenaAssets($session->readEffectBattlePreview($effect, 0))];

    expect($previews())->toBe(['Graphics/Battlebacks/Cave.png', 'Graphics/Battlebacks/Cave.png']);

    $session->applyBattleTest(['troop' => 'Pair', 'terrain' => 'grove']);
    expect($previews())->toBe(['Graphics/Battlebacks/Road.png', 'Graphics/Battlebacks/Road.png']);

    $session->applyBattleTest(['troop' => 'Pair', 'terrain' => 'meadow', 'arena' => 'arena.road']);
    expect($previews())->toBe(['Graphics/Battlebacks/Road.png', 'Graphics/Battlebacks/Road.png']);

    $session->undo();
    $session->undo();
    expect($previews())->toBe(['Graphics/Battlebacks/Cave.png', 'Graphics/Battlebacks/Cave.png']);
});

it('carries the terrain choices and the chosen terrain through the GUI session protocol, one undo step', function () {
    $root = useBattleTestTerrains(battleTestProject());
    $input = fopen('php://memory', 'r');
    $output = fopen('php://memory', 'w+');
    $diagnostics = fopen('php://memory', 'w+');
    $host = new SessionHost($input, $output, $diagnostics);
    $request = static fn(string $method, array $params = []): array =>
        $host->handle(json_encode(['id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR));

    try {
        expect($request('hello', ['protocol' => SessionHost::PROTOCOL, 'project' => $root]))->toHaveKey('result');
        $described = $request('battleTest.describe')['result'];
        expect($described['terrains'])->toBe(['meadow', 'grove'])->and($described['terrain'])->toBeNull();

        $draft = $request('battleTest.describe', ['battleTest' => ['troop' => 'Pair', 'terrain' => 'meadow']])['result'];
        expect($draft['terrain'])->toBe('meadow')
            ->and($request('battleTest.describe')['result']['terrain'])->toBeNull();

        $applied = $request('battleTest.apply', ['battleTest' => ['troop' => 'Pair', 'terrain' => 'grove']])['result'];
        expect($applied['terrain'])->toBe('grove')
            ->and($applied['battleTest'])->toBe(['troop' => 'Pair', 'terrain' => 'grove'])
            ->and($request('battleTest.apply', ['battleTest' => ['terrain' => 'Deep Woods']])['error']['kind'])->toBe('refusal');

        $request('history.undo');
        expect($request('battleTest.describe')['result']['terrain'])->toBeNull();
        rewind($diagnostics);
        expect(stream_get_contents($diagnostics))->toBe('');
    } finally {
        $host->run();
        fclose($input);
        fclose($output);
        fclose($diagnostics);
    }
});
