<?php

declare(strict_types=1);

use Ichiloto\Editor\Editor;

/**
 * Returns the game project used by optional production-verification tests.
 */
function gameSourceRoot(): ?string
{
    $pinned = getenv('ICHILOTO_GAME_SRC');

    return is_string($pinned) && $pinned !== '' && is_file($pinned . '/assets/Data/items.php')
        ? (realpath($pinned) ?: null)
        : null;
}

require_once __DIR__ . '/Support/TemporaryFixtures.php';

// The Engine's and the Editor's diagnostics from this process go with its
// fixtures, never into a log another run or the author keeps.
Ichiloto\Engine\Util\Debug::configure(['log_directory' => TemporaryFixtures::getDiagnosticsDirectory()]);
Ichiloto\Editor\Debug\Debug::setLogDirectory(TemporaryFixtures::getDiagnosticsDirectory());

/**
 * Removes every throwaway fixture a test made, whether it passed or not.
 *
 * A test that builds a project and then fails would otherwise leave it in
 * the temporary directory for good; over a full run those add up to
 * hundreds of copies. Cleaning here, after every test, is what keeps the
 * suite's footprint the size of one fixture rather than the size of the run.
 * A fixture that cannot be removed fails the test that made it.
 */
if (new ReflectionProperty(Pest\TestSuite::class, 'instance')->getValue() instanceof Pest\TestSuite) {
    // Only under the Pest runner. A script that loads this file for its
    // helpers -- a reproduction, a probe -- has its fixtures removed when it
    // ends, by the registry that made them.
    uses()->afterEach(function (): void {
        cleanUpTemporaryProjects();
    })->in(__DIR__ . '/Unit');
}

/**
 * Builds an unbooted editor over a throwaway copy of the fixture project, so
 * a test may exercise the real save paths.
 */
function deletionEditor(string $root): Editor
{
    $editor = createEditorForTesting($root);
    setEditorProperty($editor, 'workspace', Ichiloto\Editor\ProjectWorkspace::fromProject($root));
    setEditorProperty($editor, 'lastTerminalSize', ['width' => 120, 'height' => 40]);
    setEditorProperty($editor, 'isRunning', true);

    return $editor;
}

/**
 * Opens the Database screen on a category with the entry list focused.
 */
function openDatabaseCategory(Editor $editor, string $category): void
{
    callEditorMethod($editor, 'dispatchInput', "\x04");
    setEditorProperty($editor, 'databaseCategoryIndex', Ichiloto\Editor\Database\DatabaseCatalog::indexOf($category));
    setEditorProperty($editor, 'databaseFocus', 'database_list');
}

/**
 * Loads one schema-driven Database category from a project root.
 */
function loadRecordDatabase(string $projectRoot, string $categoryKey): Ichiloto\Editor\Database\ProjectRecordDatabase
{
    $schema = Ichiloto\Editor\Database\RecordSchemaCatalog::forKey($categoryKey);

    if ($schema === null) {
        throw new RuntimeException("No record schema for category {$categoryKey}.");
    }

    return Ichiloto\Editor\Database\ProjectRecordDatabase::fromProject($projectRoot, $schema);
}

/**
 * Hashes every file under a directory, keyed by relative path.
 *
 * Proving that an operation wrote nothing -- or wrote exactly one file --
 * is something several suites need, so the matrix lives here.
 *
 * @param string $directory The directory.
 * @return array<string, string> The SHA-256 matrix.
 */
function sourceHashTree(string $directory): array
{
    $hashes = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $hashes[substr($file->getPathname(), strlen($directory) + 1)] = hash_file('sha256', $file->getPathname());
        }
    }

    ksort($hashes);

    return $hashes;
}

/**
 * Returns the absolute path of a test fixture.
 */
function fixturePath(string $relativePath = ''): string
{
    $root = __DIR__ . '/Fixtures';

    return $relativePath === '' ? $root : $root . '/' . ltrim($relativePath, '/');
}

/**
 * Copies the sample fixture project into a throwaway directory so a test may
 * exercise real save paths without ever touching the checked-in fixture.
 */
function makeTemporaryProject(string $prefix = 'ichiloto-editor-'): string
{
    $root = TemporaryFixtures::createDirectory($prefix);
    copyDirectoryRecursively(fixturePath('sample-project'), $root);

    return $root;
}

/**
 * Makes an empty, owned throwaway directory for a test to lay out itself.
 *
 * @param string $prefix The start of the directory's name.
 * @return string The directory, removed when the running test ends.
 */
function makeTemporaryDirectory(string $prefix): string
{
    return TemporaryFixtures::createDirectory($prefix);
}

/**
 * Makes an empty, owned throwaway file, such as a PHP source to require.
 *
 * @param string $prefix The start of the file's name.
 * @param string $suffix The end of the file's name, such as `.php`.
 * @return string The file, removed when the running test ends.
 */
function makeTemporaryFile(string $prefix, string $suffix = ''): string
{
    return TemporaryFixtures::createFile($prefix, $suffix);
}

/**
 * Reserves an owned throwaway path that does not exist yet, for the code
 * under test to create itself.
 *
 * @param string $prefix The start of the path's name.
 * @param string $suffix The end of the path's name, such as `.php`.
 * @return string The path, removed when the running test ends.
 */
function reserveTemporaryPath(string $prefix, string $suffix = ''): string
{
    return TemporaryFixtures::reservePath($prefix, $suffix);
}

/**
 * Registers a throwaway path for removal when the running test ends.
 *
 * Every fixture the helpers above make is registered; a test that names
 * its own path under the temporary directory registers it the same way, so
 * its cleanup does not depend on the test reaching its last line.
 *
 * @param string $root The file or directory to remove after the test.
 * @return string The same path, for chaining.
 */
function rememberTemporaryProject(string $root): string
{
    return TemporaryFixtures::register($root);
}

/**
 * Removes every registered throwaway fixture, failing loudly when the
 * filesystem refuses one.
 */
function cleanUpTemporaryProjects(): void
{
    $problems = TemporaryFixtures::removeAll();

    if ($problems !== []) {
        throw new RuntimeException("Temporary fixtures could not be removed:\n  " . implode("\n  ", $problems));
    }
}

/**
 * Copies project assets and configuration into a test-owned directory.
 * Audio is read-only in these fixtures. The edited assets have separate files.
 */
function copyLastLegendFixture(string $game, string $root): void
{
    $assets = $root . '/assets';
    if (! mkdir($assets, 0o777, true)) {
        throw new RuntimeException('Unable to create the Last Legend fixture.');
    }

    $sources = [];
    foreach (new FilesystemIterator($game . '/assets', FilesystemIterator::SKIP_DOTS) as $asset) {
        if ($asset->getFilename() === 'Audio') {
            if (! symlink($asset->getPathname(), $assets . '/Audio')) {
                throw new RuntimeException('Unable to link the Last Legend fixture audio.');
            }
            continue;
        }
        $sources[] = $asset->getPathname();
    }

    if (PHP_OS_FAMILY === 'Darwin' && function_exists('proc_open') && is_executable('/bin/cp')) {
        // macOS cp makes independently writable clones where the volume supports them.
        $process = proc_open(['/bin/cp', '-cRL', ...$sources, $assets],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => STDERR], $pipes);
        if (! is_resource($process) || proc_close($process) !== 0) {
            throw new RuntimeException('Unable to copy the Last Legend fixture assets.');
        }
    } else {
        foreach ($sources as $source) {
            $target = $assets . '/' . basename($source);
            if (is_dir($source)) {
                mkdir($target);
                copyDirectoryRecursively($source, $target);
            } else {
                copy($source, $target);
            }
        }
    }

    foreach (['config.php', 'ichiloto.json', 'input.php', 'composer.json'] as $entry) {
        if (is_file($game . '/' . $entry) && ! copy($game . '/' . $entry, $root . '/' . $entry)) {
            throw new RuntimeException('Unable to copy Last Legend fixture file ' . $entry . '.');
        }
    }
}

/**
 * Recursively copies a directory tree.
 */
function copyDirectoryRecursively(string $source, string $destination): void
{
    foreach (scandir($source) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $sourcePath = $source . '/' . $entry;
        $destinationPath = $destination . '/' . $entry;

        if (is_dir($sourcePath)) {
            @mkdir($destinationPath, 0777, true);
            copyDirectoryRecursively($sourcePath, $destinationPath);
            continue;
        }

        copy($sourcePath, $destinationPath);
    }
}

/**
 * Removes a throwaway directory tree now, failing loudly when the
 * filesystem refuses part of it.
 */
function removeDirectoryRecursively(string $directory): void
{
    if (! is_dir($directory) || is_link($directory)) {
        return;
    }

    $problems = TemporaryFixtures::removePath($directory);

    if ($problems !== []) {
        throw new RuntimeException("Temporary fixture could not be removed:\n  " . implode("\n  ", $problems));
    }
}

/**
 * Creates an Editor instance for white-box tests without booting a terminal
 * session, and immediately restores the global handlers its constructor
 * installs so test failures surface normally.
 */
function createEditorForTesting(string $projectRoot): Editor
{
    $editor = new Editor($projectRoot);
    restore_error_handler();
    restore_exception_handler();

    return $editor;
}

/**
 * Sets a private Editor property by reflection.
 */
function setEditorProperty(Editor $editor, string $property, mixed $value): void
{
    new ReflectionProperty(Editor::class, $property)->setValue($editor, $value);
}

/**
 * Reads a private Editor property by reflection.
 */
function getEditorProperty(Editor $editor, string $property): mixed
{
    return new ReflectionProperty(Editor::class, $property)->getValue($editor);
}

/**
 * Makes a temporary project's System category one the editor cannot write,
 * as a real project's can be: its file returns a list, not the one map of
 * settings the editor rewrites. Returns the category's key.
 */
function makeUnwritableCategory(string $root): string
{
    file_put_contents($root . '/assets/Data/system.php', "<?php\n\nreturn ['one setting', 'another'];\n");

    return 'system';
}

/**
 * Invokes a private Editor method by reflection.
 */
function callEditorMethod(Editor $editor, string $method, mixed ...$arguments): mixed
{
    return new ReflectionMethod(Editor::class, $method)->invoke($editor, ...$arguments);
}

/**
 * Renders one full editor frame into a string using the same output
 * buffering the live loop uses, with the terminal size pinned.
 *
 * The project theme is applied exactly as boot() applies it, so the snapshot
 * shows what an author actually sees rather than the unthemed defaults.
 */
function renderGoldenFrame(int $width, int $height): string
{
  $editor = createEditorForTesting(fixturePath('sample-project'));
  setEditorProperty($editor, 'workspace', \Ichiloto\Editor\ProjectWorkspace::fromProject(fixturePath('sample-project')));
  callEditorMethod($editor, 'applyProjectTheme');
  setEditorProperty($editor, 'lastTerminalSize', ['width' => $width, 'height' => $height]);

  ob_start();

  try {
    callEditorMethod($editor, 'renderFullScreen');
  } finally {
    $frame = (string) ob_get_clean();
  }

  return $frame;
}

/**
 * Renders a frame the way a terminal would draw it: plain text, no escapes.
 *
 * The manual shows a picture of the shell, and a picture drawn by hand goes
 * stale the first time a pane changes. This renders the real one.
 *
 * @param int $width The terminal width.
 * @param int $height The terminal height.
 * @return string The frame as it appears on screen.
 */
function renderPlainFrame(int $width, int $height): string
{
    return plainTextOfFrame(renderGoldenFrame($width, $height), $width, $height);
}

/**
 * Renders one editor's full screen the way a terminal would draw it.
 *
 * @param Editor $editor The editor, in whatever state a test put it.
 * @param int $width The terminal width.
 * @param int $height The terminal height.
 * @return string The frame as it appears on screen.
 */
function renderEditorPlainFrame(Editor $editor, int $width, int $height): string
{
    setEditorProperty($editor, 'lastTerminalSize', ['width' => $width, 'height' => $height]);
    ob_start();

    try {
        callEditorMethod($editor, 'renderFullScreen');
    } finally {
        $frame = (string) ob_get_clean();
    }

    return plainTextOfFrame($frame, $width, $height);
}

/**
 * Replays a frame's cursor moves and text into a plain grid.
 *
 * @param string $frame The escape-coded frame.
 * @param int $width The terminal width.
 * @param int $height The terminal height.
 * @return string The frame as it appears on screen.
 */
function plainTextOfFrame(string $frame, int $width, int $height): string
{
    $screen = array_fill(0, $height, array_fill(0, $width, ' '));
    $row = 0;
    $column = 0;

    foreach (preg_split('/(\x1b\[[0-9;?]*[A-Za-z])/', $frame, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $chunk) {
        if ($chunk === '') {
            continue;
        }

        if (preg_match('/^\x1b\[(\d+);(\d+)H$/', $chunk, $matches) === 1) {
            $row = (int) $matches[1] - 1;
            $column = (int) $matches[2] - 1;

            continue;
        }

        if (str_starts_with($chunk, "\x1b")) {
            continue;
        }

        foreach (preg_split('//u', $chunk, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
            if ($row >= 0 && $row < $height && $column >= 0 && $column < $width) {
                $screen[$row][$column] = $character;
            }

            $column++;
        }
    }

    $lines = array_filter(
        array_map(static fn(array $cells): string => rtrim(implode('', $cells)), $screen),
        static fn(string $line): bool => $line !== '',
    );

    return implode("\n", $lines);
}

require_once __DIR__ . '/Support/CutsceneFixtures.php';

require_once __DIR__ . '/Support/ValidationFixtures.php';

require_once __DIR__ . '/Support/FileSetFixtures.php';

require_once __DIR__ . '/Support/MapFixtures.php';
require_once __DIR__ . '/Support/LayeredMapFixtures.php';
require_once __DIR__ . '/Support/MapGraphicsFixtures.php';
require_once __DIR__ . '/Support/AuthoringCanvasFixtures.php';
require_once __DIR__ . '/Support/PhysicalOccupancyFixtures.php';
require_once __DIR__ . '/Support/MapLineFixtures.php';
require_once __DIR__ . '/Support/TreeBrushFixtures.php';
require_once __DIR__ . '/Support/BuildingFixtures.php';
require_once __DIR__ . '/Support/TerrainKindFixtures.php';
require_once __DIR__ . '/Support/MapLandmarkFixtures.php';
require_once __DIR__ . '/Support/EventRecordFixtures.php';

require_once __DIR__ . '/Support/BattleEntryFixtures.php';

require_once __DIR__ . '/Support/MapMetadataFixtures.php';

require_once __DIR__ . '/Support/BattleFormationFixtures.php';
require_once __DIR__ . '/Support/BattleStageFixtures.php';
require_once __DIR__ . '/Support/GroundSpanStripFixtures.php';
require_once __DIR__ . '/Support/IndicatorPathFixtures.php';
require_once __DIR__ . '/Support/CanvasGroupScaleFixtures.php';

require_once __DIR__ . '/Support/DialogueFixtures.php';

require_once __DIR__ . '/Support/NpcFixtures.php';

/**
 * Authors a project's skill catalogue as record files, one per skill and
 * numbered in the given order, replacing any records already there: the
 * fixture form of `assets/Data/Skills`.
 *
 * @param string $root The project root.
 */
function writeSkillRecords(string $root, \Ichiloto\Engine\Entities\Skills\Skill ...$skills): void
{
    $directory = $root . '/assets/Data/' . \Ichiloto\Engine\Entities\Skills\SkillCatalog::DIRECTORY;

    if (! is_dir($directory)) {
        mkdir($directory, 0777, true);
    }

    array_map(unlink(...), glob($directory . '/*.php') ?: []);

    foreach (array_values($skills) as $index => $skill) {
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($skill->name)) ?? '', '-');
        $data = var_export(\Ichiloto\Engine\Entities\Skills\SkillRecord::writeSkill($skill), true);
        file_put_contents(
            sprintf('%s/%04d-%s.php', $directory, $index + 1, $slug),
            "<?php\n\nreturn ['class' => \\Ichiloto\\Engine\\Entities\\Skills\\Skill::class, 'data' => {$data}];\n",
        );
    }
}

/**
 * Authors a project's inventory as record files, items under Items/,
 * weapons under Weapons/, armors and accessories under Armors/, each folder
 * numbered in the given order, with the items.php barrel that loads them,
 * replacing any inventory already there: the fixture form of a project's
 * items, weapons and armors.
 *
 * @param string $root The project root.
 * @return list<string> Each definition's record file, relative to the project root, in the given order.
 */
function writeItemRecords(string $root, \Ichiloto\Engine\Entities\Inventory\InventoryItem ...$items): array
{
    $data = $root . '/assets/Data';

    foreach (\Ichiloto\Engine\Entities\Inventory\ItemCatalog::DIRECTORIES as $folder) {
        is_dir("$data/$folder") || mkdir("$data/$folder", 0777, true);
        array_map(unlink(...), glob("$data/$folder/*.php") ?: []);
    }

    $numbers = [];
    $files = [];

    foreach ($items as $item) {
        $folder = match (true) {
            $item instanceof \Ichiloto\Engine\Entities\Inventory\Items\Item => 'Items',
            $item instanceof \Ichiloto\Engine\Entities\Inventory\Weapons\Weapon => 'Weapons',
            default => 'Armors',
        };
        $numbers[$folder] = ($numbers[$folder] ?? 0) + 1;
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($item->name)) ?? '', '-');
        $file = sprintf('assets/Data/%s/%04d-%s.php', $folder, $numbers[$folder], $slug);
        $record = var_export(\Ichiloto\Engine\Entities\Inventory\ItemRecord::writeItem($item), true);
        file_put_contents("$root/$file", "<?php\n\nreturn ['class' => \\Ichiloto\\Engine\\Entities\\Inventory\\InventoryItem::class, 'data' => {$record}];\n");
        $files[] = $file;
    }

    file_put_contents("$data/items.php", "<?php\n\nreturn \\Ichiloto\\Engine\\Entities\\Inventory\\ItemCatalog::loadProjectItems(dirname(__DIR__));\n");

    return $files;
}

/**
 * The definitions an old-style items.php source returns, so a fixture can
 * keep its readable constructor code and be written as records.
 *
 * @return list<\Ichiloto\Engine\Entities\Inventory\InventoryItem>
 */
function itemsFromSource(string $source): array
{
    $path = makeTemporaryFile('ichiloto-items-', '.php');
    file_put_contents($path, $source);

    return array_values((static fn(): mixed => require $path)());
}

/**
 * The synthetic sample project's inventory, read once: what map save
 * warnings check a chest's reward against.
 */
/**
 * The messages of the pre-save checks of a map, whatever their severity.
 *
 * @param array<string, Ichiloto\Editor\ProjectMap> $mapsById
 * @return list<string>
 */
function mapValidatorMessages(Ichiloto\Editor\ProjectMap $map, array $mapsById): array
{
    return array_map(static fn(Ichiloto\Editor\Validation\Issue $issue): string => $issue->message,
        Ichiloto\Editor\Validation\MapValidator::validate($map, $mapsById, mapValidatorInventory()));
}

function mapValidatorInventory(): \Ichiloto\Editor\Database\InventoryCatalog
{
    static $catalog = null;

    return $catalog ??= \Ichiloto\Editor\Database\InventoryCatalog::fromWorkspace(
        \Ichiloto\Editor\ProjectWorkspace::fromProject(makeTemporaryProject('ichiloto-map-validator-')),
    );
}
