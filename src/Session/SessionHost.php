<?php

declare(strict_types=1);

namespace Ichiloto\Editor\Session;

use Ichiloto\Engine\Animations\Timelines\EffectPresentation;
use Ichiloto\Engine\Entities\Enemies\EnemyHabitat;
use Ichiloto\Engine\UI\Presentation\ToolTheme;
use Ichiloto\Editor\Canvas\PieceOwnership;
use Ichiloto\Editor\Console\ConsoleBinary;
use Ichiloto\Editor\Console\ProjectCreator;
use Ichiloto\Editor\Playtest\PlaytestStart;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Serves an {@see EditorSession} to a native editor over a child process's
 * standard streams: one JSON request per line in, one JSON response per line
 * out. Diagnostics go to standard error, never into the protocol.
 *
 * A request is `{"id": n, "method": "...", "params": {...}}`. Its response
 * carries the same id and either `result`, or `error` with a `kind`:
 * `refusal` for an edit or read the session will not make (the author reads
 * the message), `request` for a malformed or unknown request, `failure` for
 * anything unexpected. The first request must be `hello`, which opens the
 * project and agrees the protocol version. Two requests need no project:
 * `project.create`, and `tools.theme`, which names the file holding the
 * Engine's tool chrome so a native editor draws the same tool palette as
 * the Engine's own tool screens.
 */
final class SessionHost
{
    public const int PROTOCOL = 1;

    /** The session the host serves, once a client has said hello. */
    public private(set) ?EditorSession $session = null;

    /**
     * @param resource $input
     * @param resource $output
     * @param resource $diagnostics
     */
    public function __construct(private $input, private $output, private $diagnostics)
    {
    }

    /** Serves requests until the input closes. */
    public function run(): void
    {
        while (($line = fgets($this->input)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $this->write($this->handle($line));
        }
        // The editor has gone: nothing it started may outlive it.
        $this->close();
    }

    /** Closes the session: nothing it started outlives it, and a change set it left open is undone. */
    public function close(): void
    {
        $this->session?->close();
        $this->session = null;
    }

    /**
     * Answers one request line.
     *
     * @return array<string, mixed>
     */
    public function handle(string $line): array
    {
        try {
            $request = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            return ['id' => null, 'error' => ['kind' => 'request', 'message' => 'Not JSON: ' . $error->getMessage()]];
        }
        $id = is_array($request) ? ($request['id'] ?? null) : null;
        $method = is_array($request) && is_string($request['method'] ?? null) ? $request['method'] : '';
        $params = is_array($request) && is_array($request['params'] ?? null) ? $request['params'] : [];

        try {
            if (in_array($method, ['tileset.setOccupancy', 'occupancy.previewPiece', 'occupancy.stampPiece'], true)) {
                // Preserve JSON object/list identity for this strict mask contract.
                $wire = json_decode($line, false, 64, JSON_THROW_ON_ERROR);
                foreach (['expected', 'value'] as $key) {
                    if (($wire->params ?? null) instanceof \stdClass && property_exists($wire->params, $key)) {
                        $params[$key] = $wire->params->{$key};
                    }
                }
            }
            return ['id' => $id, 'result' => $this->dispatch($method, $params)];
        } catch (SessionRefusal $refusal) {
            return ['id' => $id, 'error' => ['kind' => 'refusal', 'message' => $refusal->getMessage()]];
        } catch (InvalidRequest $invalid) {
            return ['id' => $id, 'error' => ['kind' => 'request', 'message' => $invalid->getMessage()]];
        } catch (Throwable $failure) {
            fwrite($this->diagnostics, sprintf("[session-host] %s: %s\n%s\n", $failure::class, $failure->getMessage(),
                $failure->getTraceAsString()));

            return ['id' => $id, 'error' => ['kind' => 'failure', 'message' => $failure->getMessage()]];
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|list<array<string, mixed>>
     */
    private function dispatch(string $method, array $params): array
    {
        if ($method === 'hello') {
            $protocol = $params['protocol'] ?? null;
            if ($protocol !== self::PROTOCOL) {
                throw new InvalidRequest(sprintf('This host speaks protocol %d, not %s.', self::PROTOCOL, var_export($protocol, true)));
            }
            $this->session = EditorSession::open(self::requireString($params, 'project'));

            return ['protocol' => self::PROTOCOL, 'project' => $this->session->describeProject()];
        }

        // The tool palette is the Engine's, the same for every game: the file this host's Engine reads.
        if ($method === 'tools.theme') {
            return ['path' => self::locateToolTheme()];
        }

        // Creating a project needs none open: an editor with no project offers it.
        if ($method === 'project.create') {
            try {
                return ['root' => new ProjectCreator(ConsoleBinary::discover())->createProject(
                    self::requireString($params, 'title'),
                    self::requireString($params, 'directory'),
                    self::readOptionalString($params, 'hero'),
                    self::readOptionalString($params, 'battleEngine'),
                    ($params['install'] ?? false) === true,
                )];
            } catch (RuntimeException $refused) {
                throw new SessionRefusal($refused->getMessage(), previous: $refused);
            }
        }

        $session = $this->session ?? throw new InvalidRequest('Say hello with a project first.');

        return match ($method) {
            'project.search' => $session->searchProject(self::requireString($params, 'query')),
            'maps.list' => $session->describeMaps(),
            'maps.kinds' => $session->listMapKinds(),
            'map.create' => $session->createMap(
                is_string($params['name'] ?? null) ? $params['name'] : null,
                is_string($params['kind'] ?? null) ? $params['kind'] : null,
                self::requireInt($params, 'width'),
                self::requireInt($params, 'height'),
                self::readOptionalString($params, 'id'),
            ),
            'map.duplicate' => $session->duplicateMap(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::readOptionalString($params, 'to')),
            'map.move' => $session->moveMap(
                self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::readOptionalString($params, 'destination'), ($params['confirm'] ?? false) === true,
                self::readOptionalString($params, 'to'),
            ),
            'map.delete' => $session->deleteMap(self::requireString($params, 'map'), ($params['confirm'] ?? false) === true),
            'map.insertLines' => $session->insertMapLines(
                self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'axis'), self::requireInt($params, 'at'), self::requireInt($params, 'count'),
                self::readOptionalString($params, 'answer'), self::readOptionalString($params, 'confirm'),
            ),
            'map.removeLines' => $session->removeMapLines(
                self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'axis'), self::requireInt($params, 'at'), self::requireInt($params, 'count'),
                is_array($params['landing'] ?? null) ? $params['landing'] : null,
                self::readOptionalString($params, 'answer'), self::readOptionalString($params, 'confirm'),
            ),
            'trees.types' => $session->listTreeTypes(self::requireString($params, 'map')),
            'trees.draw' => $session->drawTrees(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireArray($params, 'cells'), is_array($params['types'] ?? null) ? array_values(array_filter($params['types'], is_string(...))) : [],
                ($params['erase'] ?? false) === true),
            'map.read' => $session->readMap(self::requireString($params, 'map')),
            'worldObjects.read' => $session->readWorldObject(self::requireString($params, 'map'), self::requireString($params, 'id')),
            'worldObjects.create' => $session->createWorldObject(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'id'), self::requireInt($params, 'x'), self::requireInt($params, 'y'),
                self::readOptionalString($params, 'resource'), self::readOptionalString($params, 'text')),
            'saveCompatibility.captureLayout' => $session->captureSavePositionLayout(),
            'saveCompatibility.appendStep' => $session->registerSaveMigration(self::requireString($params, 'class')),
            'saveCompatibility.retireMap' => $session->retireMap(self::requireString($params, 'map'), self::requireString($params, 'into'),
                self::requireCell($params, 'to'), self::readOptionalLandings($params)),
            'saveCompatibility.alias' => $session->addSaveAlias(self::requireString($params, 'category'), self::requireString($params, 'from'),
                self::requireString($params, 'to')),
            'areas.read' => $session->readAreas(self::requireString($params, 'map')),
            'areas.create' => $session->createArea(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::readOptionalString($params, 'id'), EditorSession::readAreaShape($params)),
            'areas.setArea' => $session->setArea(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'id'), EditorSession::readAreaShape($params)),
            'areas.rename' => $session->renameArea(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'id'), self::requireString($params, 'to')),
            'areas.delete' => $session->deleteArea(self::requireString($params, 'map'), self::requireInt($params, 'revision'), self::requireString($params, 'id')),
            'worldObjects.delete' => $session->deleteWorldObject(self::requireString($params, 'map'), self::requireInt($params, 'revision'), self::requireString($params, 'id')),
            'worldObjects.apply' => $session->applyWorldObject(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'id'), self::requireArray($params, 'key'), self::requireString($params, 'value')),
            'worldObjects.add', 'worldObjects.remove' => $session->changeWorldObjectItem(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'id'), self::requireArray($params, 'key'), $method === 'worldObjects.remove'),
            'worldObjects.place' => $session->placeWorldObject(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'id'), self::requireInt($params, 'x'), self::requireInt($params, 'y'),
                is_bool($params['coverage'] ?? false) ? ($params['coverage'] ?? false) : throw new InvalidRequest('"coverage" must be a boolean.')),
            'worldObjects.setCoverage' => $session->setWorldObjectCoverage(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'id'), self::requireCells($params)),
            'worldObjects.setTiles' => $session->setWorldObjectTiles(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'id'), self::requireString($params, 'layer'), self::requireArray($params, 'cells')),
            'worldObjects.unsetTiles' => $session->unsetWorldObjectTiles(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'id'), self::requireString($params, 'layer'), self::requireArray($params, 'cells')),
            'worldObjects.move' => $session->moveWorldObject(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'id'), self::requireInt($params, 'dx'), self::requireInt($params, 'dy'), self::readChoices($params)),
            'worldObjects.moveVariant' => $session->moveWorldObjectVariant(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'id'), self::requireString($params, 'variant'), self::requireInt($params, 'offset')),
            'canvas.exchange' => $session->exchangeAuthoringCanvas(self::requireString($params, 'map'), self::requireLines($params, 'events'),
                isset($params['variants']) ? self::requireArray($params, 'variants') : [], isset($params['seconds']) ? self::requireNumber($params, 'seconds') : 0,
                self::readOptionalString($params, 'sessionId'), self::readPieceArt($params)),
            'canvas.close' => $session->closeAuthoringCanvas(self::requireString($params, 'map')),
            'map.world' => $session->readWorld(self::requireString($params, 'map'),
                is_bool($params['tileShadows'] ?? false) ? ($params['tileShadows'] ?? false) : throw new InvalidRequest('"tileShadows" must be a boolean.')),
            'tiles.palette' => $session->readTilePalette(self::requireString($params, 'map')),
            'tilesets.preview' => $session->readTilesetPreview(self::requireInt($params, 'index')),
            'tileset.setOccupancy' => $session->setTilesetOccupancy(
                self::requireInt($params, 'index'), self::requireFootprintId($params, 'tileset'), self::requireFootprintId($params, 'piece'),
                self::requireFootprint($params, 'expected'), self::requireFootprint($params, 'value'),
            ),
            'tilesets.mark' => array_key_exists('tiles', $params)
                ? $session->setTilesetMarks(self::requireInt($params, 'index'), self::requireString($params, 'mark'), self::requireTileList($params),
                    self::readOptionalBool($params, 'marked', true))
                : $session->toggleTilesetMark(
                    self::requireInt($params, 'index'),
                    self::requireString($params, 'mark'),
                    self::requireInt($params, 'tile'),
                ),
            'tilesets.appearance' => $session->setTileAppearance(
                self::requireInt($params, 'index'),
                self::requireString($params, 'tileset'),
                self::requireSelectors($params),
                self::readOptionalString($params, 'appearance'),
            ),
            'assets.import' => $session->importAsset(self::requireString($params, 'source'), self::requireString($params, 'destination'),
                self::readOptionalBool($params, 'replace')),
            'tilesets.freeCells' => $session->readTilesetFreeCells(self::requireInt($params, 'index'), self::requireString($params, 'tileset')),
            'tilesets.imageCells' => $session->readImageCells(self::requireInt($params, 'index'), self::requireString($params, 'tileset'),
                self::requireString($params, 'source')),
            'tilesets.copyCells' => $session->copyTilesetCells(self::requireInt($params, 'index'), self::requireString($params, 'tileset'),
                self::requireString($params, 'source'), self::requireCell($params, 'from'), self::requireCell($params, 'size'),
                self::requireInt($params, 'tile')),
            'tilesets.createPiece' => $session->createTilesetPiece(self::requireInt($params, 'index'), self::requireString($params, 'tileset'),
                self::requireString($params, 'name'), self::requireString($params, 'layer'), self::requireString($params, 'tileLayer'),
                self::requireTileRows($params)),
            'tilesets.setPieceGlyph' => $session->setTilesetPieceGlyph(self::requireInt($params, 'index'), self::requireString($params, 'tileset'),
                self::requireString($params, 'piece'), self::requireInt($params, 'x'), self::requireInt($params, 'y'),
                self::requireString($params, 'glyph'), self::readOptionalString($params, 'color')),
            'tilesets.setPieceDoor' => $session->setTilesetPieceDoor(self::requireInt($params, 'index'), self::requireString($params, 'tileset'),
                self::requireString($params, 'piece'), self::requireInt($params, 'x'), self::requireInt($params, 'y'),
                self::readOptionalString($params, 'entrance')),
            'audio.play' => $session->playAudio(self::requireString($params, 'kind'), self::requireString($params, 'name')),
            'audio.stop' => $session->stopAudio(),
            'audio.status' => $session->describeAudio(),
            'tiles.read' => $session->readTiles(self::requireString($params, 'map')),
            'tiles.stamp' => $session->stampTiles(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'layer'),
                self::requireTileCells($params),
                is_string($params['label'] ?? null) ? $params['label'] : 'Place tiles',
                self::readTileChoices($params),
            ),
            'tiles.paint' => $session->paintTiles(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'layer'),
                self::requireCells($params),
                self::requireInt($params, 'tile'),
                is_string($params['label'] ?? null) ? $params['label'] : 'Place tiles',
                self::readTileChoices($params),
            ),
            'canvas.shape' => $session->getToolShape(
                self::requireString($params, 'map'),
                self::requireString($params, 'tool'),
                self::requireCell($params, 'from'),
                self::requireCell($params, 'to'),
                self::requireInt($params, 'size'),
                array_key_exists('path', $params) ? self::requireCells(['cells' => $params['path']]) : [],
            ),
            'canvas.fill' => $session->getFillRegion(
                self::requireString($params, 'map'),
                self::requireInt($params, 'x'),
                self::requireInt($params, 'y'),
                self::readOptionalString($params, 'layer'),
                self::readOptionalString($params, 'tileLayer'),
            ),
            'canvas.fillOccupancy' => $session->getOccupancyFillRegion(
                self::requireString($params, 'map'),
                self::requireInt($params, 'x'),
                self::requireInt($params, 'y'),
                self::requireInt($params, 'revision'),
            ),
            'pieces.list' => $session->listPieces(self::requireString($params, 'map')),
            'pieces.preview' => $session->previewPiece(
                self::requireString($params, 'map'),
                self::requireString($params, 'piece'),
                self::requireCell($params, 'from'),
                self::requireCell($params, 'to'),
                self::readOptionalString($params, 'color'),
                self::readPieceOwnership($params),
            ),
            'pieces.place' => array_key_exists('origins', $params)
                ? $session->placePieceCopies(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                    self::requireString($params, 'piece'), self::requireCells(['cells' => $params['origins']]), self::readOptionalString($params, 'color'),
                    self::readOptionalBool($params, 'footprint'), self::readPieceOwnership($params))
                : $session->placePiece(
                    self::requireString($params, 'map'),
                    self::requireInt($params, 'revision'),
                    self::requireString($params, 'piece'),
                    self::requireCell($params, 'from'),
                    self::requireCell($params, 'to'),
                    self::readOptionalString($params, 'color'),
                    self::readOptionalBool($params, 'footprint'),
                    self::readPieceOwnership($params),
                ),
            'map.review' => $session->writeMapReview(self::requireString($params, 'map'), self::requireString($params, 'directory'),
                self::readOptionalRegion($params), array_key_exists('player', $params) && $params['player'] !== null ? self::requireCell($params, 'player') : null,
                self::readOptionalString($params, 'heading')),
            'pieces.findPlaced' => $session->findPlacedPieces(self::requireString($params, 'map'), self::requireInt($params, 'x'),
                self::requireInt($params, 'y')),
            'pieces.remove' => $session->removePlacedPiece(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'piece'), self::requireInt($params, 'x'), self::requireInt($params, 'y'),
                self::readOptionalBool($params, 'footprint')),
            'pieces.move' => $session->movePlacedPiece(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'piece'), self::requireCell($params, 'from'), self::requireCell($params, 'to'),
                self::readOptionalBool($params, 'footprint'), self::readOptionalString($params, 'color')),
            'pieces.addEntrance' => $session->addPlacedPieceEntrance(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'piece'), self::requireInt($params, 'x'), self::requireInt($params, 'y'),
                self::requireInt($params, 'door')),
            'kinds.list' => $session->listKinds(self::requireString($params, 'map')),
            'kinds.preview' => $session->previewKind(
                self::requireString($params, 'map'),
                self::requireString($params, 'kind'),
                self::requireCell($params, 'from'),
                self::requireCell($params, 'to'),
            ),
            'kinds.paint' => array_key_exists('cells', $params)
                ? $session->paintKindCells(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                    self::requireString($params, 'kind'), self::requireCells($params))
                : $session->paintKind(
                    self::requireString($params, 'map'),
                    self::requireInt($params, 'revision'),
                    self::requireString($params, 'kind'),
                    self::requireCell($params, 'from'),
                    self::requireCell($params, 'to'),
                ),
            'kinds.at' => $session->readKindAt(self::requireString($params, 'map'), self::requireInt($params, 'x'), self::requireInt($params, 'y')),
            'kinds.previewConversion' => $session->previewKindConversion(self::requireString($params, 'map'),
                ($params['mapping'] ?? []) === [] ? [] : self::requireKindMapping($params)),
            'kinds.convert' => $session->convertToKinds(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireKindMapping($params)),
            'map.pieceAt' => $session->readPieceAt(self::requireString($params, 'map'), self::requireString($params, 'layer'),
                self::requireInt($params, 'x'), self::requireInt($params, 'y')),
            'selection.copy' => $session->copySelection(self::requireString($params, 'map'), self::requireString($params, 'layer'),
                self::requireInt($params, 'x'), self::requireInt($params, 'y'), self::requireInt($params, 'width'), self::requireInt($params, 'height')),
            'selection.cut' => $session->cutSelection(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'layer'), self::requireInt($params, 'x'), self::requireInt($params, 'y'),
                self::requireInt($params, 'width'), self::requireInt($params, 'height')),
            'selection.paste' => $session->pasteSelection(self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'layer'), self::requireInt($params, 'x'), self::requireInt($params, 'y'), self::readChoices($params)),
            'selection.clipboard' => $session->describeClipboard(),
            'map.coverage' => $session->readCoverage(self::requireString($params, 'map')),
            'map.passageAgreement' => $session->readPassageAgreement(self::requireString($params, 'map')),
            'map.measure' => $session->measureWalk(self::requireString($params, 'map'), self::requireCells(['cells' => $params['points'] ?? null])),
            'layer.drawTiles' => $session->drawLayerTiles(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'layer'),
                self::readChoices($params),
            ),
            'map.paint' => $session->paint(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'layer'),
                self::requireCells($params),
                self::requireString($params, 'symbol'),
                array_key_exists('color', $params) && (is_string($params['color']) || $params['color'] === null) ? $params['color'] : null,
                self::readChoices($params),
                is_string($params['label'] ?? null) ? $params['label'] : 'Paint',
            ),
            'map.paintRegion' => $session->paintRegion(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'layer'),
                self::requireInt($params, 'x'),
                self::requireInt($params, 'y'),
                self::requireLines($params, 'rows'),
                array_key_exists('color', $params) && (is_string($params['color']) || $params['color'] === null) ? $params['color'] : null,
                self::readChoices($params),
                is_string($params['label'] ?? null) ? $params['label'] : 'Paint region',
            ),
            'map.migrateOccupancy' => $session->migratePhysicalOccupancy(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
            ),
            'map.packOccupancy' => $session->packPhysicalOccupancy(
                self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::readOptionalString($params, 'answer'), self::readOptionalString($params, 'confirm'),
            ),
            'map.paintOccupancy' => $session->paintOccupancy(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireCells($params),
                self::requireInt($params, 'collision'),
                array_key_exists('label', $params) ? self::requireString($params, 'label') : 'Paint collision',
            ),
            'occupancy.previewPiece' => $session->previewOccupancyPiece(
                self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'tileset'), self::requireString($params, 'piece'),
                self::requireRecipe($params), self::requireInt($params, 'x'), self::requireInt($params, 'y'),
            ),
            'occupancy.stampPiece' => $session->stampOccupancyPiece(
                self::requireString($params, 'map'), self::requireInt($params, 'revision'),
                self::requireString($params, 'tileset'), self::requireString($params, 'piece'),
                self::requireRecipe($params), self::requireInt($params, 'x'), self::requireInt($params, 'y'),
            ),
            'layer.create' => $session->createLayer(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'name'),
                is_bool($params['decoration'] ?? false) ? ($params['decoration'] ?? false) : throw new InvalidRequest('"decoration" must be a boolean.'),
            ),
            'layer.rename' => $session->renameLayer(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'layer'),
                self::requireString($params, 'name'),
                is_bool($params['confirm'] ?? false) ? ($params['confirm'] ?? false) : throw new InvalidRequest('"confirm" must be a boolean.'),
            ),
            'layer.remove' => $session->removeLayer(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'layer'),
                is_bool($params['confirm'] ?? false) ? ($params['confirm'] ?? false) : throw new InvalidRequest('"confirm" must be a boolean.'),
            ),
            'layer.reorder' => $session->moveLayer(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'layer'),
                is_int($params['order'] ?? null) || ! isset($params['order']) ? ($params['order'] ?? null) : throw new InvalidRequest('"order" must be an integer.'),
                is_string($params['direction'] ?? null) || ! isset($params['direction']) ? ($params['direction'] ?? null) : throw new InvalidRequest('"direction" must be "above" or "below".'),
                is_bool($params['confirm'] ?? false) ? ($params['confirm'] ?? false) : throw new InvalidRequest('"confirm" must be a boolean.'),
            ),
            'layer.decoration' => $session->setLayerDecoration(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'layer'),
                is_bool($params['decoration'] ?? null) ? $params['decoration'] : throw new InvalidRequest('"decoration" must be a boolean.'),
                is_bool($params['confirm'] ?? false) ? ($params['confirm'] ?? false) : throw new InvalidRequest('"confirm" must be a boolean.'),
            ),
            'tileLayer.create' => $session->createTileLayer(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'name'),
            ),
            'tileLayer.rename' => $session->renameTileLayer(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'name'),
                self::requireString($params, 'newName'),
            ),
            'tileLayer.remove' => $session->removeTileLayer(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'name'),
            ),
            'tileLayer.reorder' => $session->moveTileLayer(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'name'),
                is_int($params['order'] ?? null) || ! isset($params['order']) ? ($params['order'] ?? null) : throw new InvalidRequest('"order" must be an integer.'),
                is_string($params['direction'] ?? null) || ! isset($params['direction']) ? ($params['direction'] ?? null) : throw new InvalidRequest('"direction" must be "above" or "below".'),
            ),
            'tileLayer.settings' => $session->setTileLayerSettings(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'name'),
                array_key_exists('offset', $params) && ($params['offset'] === null || (is_array($params['offset']) && array_is_list($params['offset'])
                    && count($params['offset']) === 2 && array_all($params['offset'], static fn(mixed $value): bool => is_int($value) || is_float($value))))
                    ? $params['offset'] : throw new InvalidRequest('"offset" must be two numbers, across and down, or null to inherit the tileset\'s.'),
                array_key_exists('movesWith', $params) && (is_string($params['movesWith']) || $params['movesWith'] === null)
                    ? $params['movesWith'] : throw new InvalidRequest('"movesWith" must be a gameplay layer name or null.'),
            ),
            'map.save' => $session->saveMap(self::requireString($params, 'map'),
                self::readOptionalString($params, 'answer'), self::readOptionalString($params, 'confirm')),
            'mapPlacement.apply' => $session->applyMapPlacement(
                is_array($params['context'] ?? null) ? $params['context'] : throw new InvalidRequest('A placement needs its owner.'),
                self::requireKey($params),
                is_array($params['expected'] ?? null) ? $params['expected'] : throw new InvalidRequest('A placement needs its descriptor.'),
                self::requireString($params, 'previewMap'), self::requireInt($params, 'point'),
                self::requireInt($params, 'x'), self::requireInt($params, 'y'),
                isset($params['origin']) ? self::requireCell($params, 'origin') : null,
                self::requireInt($params, 'previewRevision'),
            ),
            'inspector.read' => $session->readInspector(
                self::requireString($params, 'map'),
                is_string($params['event'] ?? null) ? $params['event'] : null,
                is_array($params['frame'] ?? []) ? ($params['frame'] ?? []) : throw new InvalidRequest('"frame" must be a list of indexes and keys.'),
            ),
            'inspector.apply' => $session->applyInspector(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                is_array($params['key'] ?? null) ? $params['key'] : throw new InvalidRequest('"key" must be the row key the inspector gave.'),
                is_scalar($params['value'] ?? null) ? (string) $params['value'] : throw new InvalidRequest('"value" must be a string, number or boolean.'),
                self::readOptionalString($params, 'answer'),
            ),
            'inspector.add' => $session->addInspectorListEntry(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireKey($params),
            ),
            'inspector.remove' => $session->removeInspectorListEntry(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireKey($params),
            ),
            'event.types' => $session->listEventTypes(),
            'event.create' => $session->createEvent(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireCells($params),
                self::requireString($params, 'type'),
                self::readOptionalString($params, 'marker'),
            ),
            'event.delete' => $session->deleteEvent(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'marker'),
            ),
            'event.move' => $session->moveEvent(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'marker'),
                self::requireInt($params, 'dx'),
                self::requireInt($params, 'dy'),
            ),
            'event.subject' => $session->setEventSubject(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'marker'),
                array_key_exists('subject', $params) && (is_string($params['subject']) || is_array($params['subject']) || $params['subject'] === null)
                    ? $params['subject'] : throw new InvalidRequest('"subject" must be {kind, id}, a world object id, or null to unbind.'),
                array_key_exists('cells', $params) ? self::requireCells($params) : [],
            ),
            'event.bounds' => $session->setEventBounds(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'marker'),
                self::requireInt($params, 'x'),
                self::requireInt($params, 'y'),
                self::requireInt($params, 'width'),
                self::requireInt($params, 'height'),
            ),
            'event.destination' => $session->setEventDestination(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'marker'),
                self::requireString($params, 'destination'),
                self::requireInt($params, 'x'),
                self::requireInt($params, 'y'),
                self::readOptionalString($params, 'heading'),
            ),
            'database.records' => $session->listDatabaseRecords(self::requireString($params, 'category')),
            'troops.page' => $session->readTroopPage(self::requireInt($params, 'index'),
                is_string($params['arena'] ?? null) ? $params['arena'] : null,
                is_array($params['moving'] ?? null) ? [self::requireInt($params['moving'], 'member'),
                    self::requireNumber($params['moving'], 'x'), self::requireNumber($params['moving'], 'depth')] : null,
                self::readOptionalBool($params, 'imageBottomFade')),
            'troops.addMember' => $session->addTroopMember(self::requireInt($params, 'index'), self::requireString($params, 'enemy')),
            'troops.removeMember' => $session->removeTroopMember(self::requireInt($params, 'index'), self::requireInt($params, 'member')),
            'troops.clearMembers' => $session->clearTroopMembers(self::requireInt($params, 'index')),
            'troops.autoName' => $session->nameTroopAfterMembers(self::requireInt($params, 'index')),
            'arenas.preview' => $session->readArenaPreview(self::requireInt($params, 'index'),
                is_int($params['troop'] ?? null) ? $params['troop'] : null,
                is_array($params['ground'] ?? null) ? $params['ground'] : [],
                is_array($params['footing'] ?? null) ? $params['footing'] : [],
                self::readOptionalBool($params, 'imageBottomFade')),
            'arenas.setFooting' => $session->setArenaFooting(self::requireInt($params, 'index'),
                match ($params['habitat'] ?? null) {
                    'land' => EnemyHabitat::LAND,
                    'water' => EnemyHabitat::WATER,
                    default => throw new InvalidRequest('"habitat" must be "land" or "water".'),
                }, self::requireArray($params, 'points')),
            'troops.align' => $session->alignTroop(self::requireInt($params, 'index')),
            'troops.arrangeAutomatically' => $session->arrangeTroopAutomatically(self::requireInt($params, 'index')),
            'troops.placeMember' => $session->placeTroopMember(self::requireInt($params, 'index'), self::requireInt($params, 'member'),
                self::requireNumber($params, 'x'), self::requireNumber($params, 'depth')),
            'actors.preview' => $session->readActorPreview(self::requireInt($params, 'index'),
                is_string($params['arena'] ?? null) ? $params['arena'] : null),
            'enemies.preview' => $session->readEnemyPreview(self::requireInt($params, 'index'),
                is_string($params['arena'] ?? null) ? $params['arena'] : null,
                self::readOptionalBool($params, 'imageBottomFade')),
            'database.record' => $session->readDatabaseRecord(
                self::requireString($params, 'category'),
                self::requireInt($params, 'index'),
                is_array($params['frame'] ?? []) ? ($params['frame'] ?? []) : throw new InvalidRequest('"frame" must be a list of indexes and keys.'),
            ),
            'database.apply' => $session->applyDatabaseRecord(
                self::requireString($params, 'category'),
                self::requireInt($params, 'index'),
                is_array($params['key'] ?? null) ? $params['key'] : throw new InvalidRequest('"key" must be the row key database.record gave.'),
                is_scalar($params['value'] ?? null) ? (string) $params['value'] : throw new InvalidRequest('"value" must be a string, number or boolean.'),
                self::readOptionalString($params, 'answer'),
                self::readOptionalString($params, 'confirm'),
            ),
            'database.applyMany' => $session->applyDatabaseRecordValues(
                self::requireString($params, 'category'),
                self::requireInt($params, 'index'),
                is_array($params['changes'] ?? null) ? array_values($params['changes']) : throw new InvalidRequest('"changes" must be a list of {key, value}.'),
                self::requireString($params, 'label'),
            ),
            'database.add' => $session->addDatabaseItem(
                self::requireString($params, 'category'),
                self::requireInt($params, 'index'),
                is_array($params['key'] ?? null) ? $params['key'] : throw new InvalidRequest('"key" must be a row key database.record gave, or {"frame": [...]}.'),
                is_bool($params['child'] ?? false) ? ($params['child'] ?? false) : throw new InvalidRequest('"child" must be a boolean.'),
            ),
            'database.remove' => $session->removeDatabaseItem(
                self::requireString($params, 'category'),
                self::requireInt($params, 'index'),
                is_array($params['key'] ?? null) ? $params['key'] : throw new InvalidRequest('"key" must be the row key database.record gave.'),
            ),
            'database.create' => $session->createDatabaseRecord(self::requireString($params, 'category'), self::readOptionalString($params, 'identity')),
            'database.duplicate' => $session->duplicateDatabaseRecord(self::requireString($params, 'category'), self::requireInt($params, 'index'),
                self::readOptionalString($params, 'identity')),
            'database.delete' => $session->deleteDatabaseRecord(self::requireString($params, 'category'), self::requireInt($params, 'index')),
            'mastery.page' => $session->readMasteryPage(self::requireInt($params, 'index')),
            'mastery.placeNode' => $session->placeMasteryNode(self::requireInt($params, 'index'), self::requireString($params, 'node'),
                self::requireNumber($params, 'x'), self::requireNumber($params, 'y')),
            'mastery.toggleRequirement' => $session->toggleMasteryRequirement(self::requireInt($params, 'index'),
                self::requireString($params, 'node'), self::requireString($params, 'requires')),
            'mastery.adopt' => $session->adoptMasterySkills(self::requireString($params, 'actor'),
                self::readOptionalString($params, 'answer'), self::readOptionalString($params, 'confirm')),
            'effects.flightRoutes' => $session->checkEffectFlightRoutes(self::requireInt($params, 'index')),
            'superMoves.migrate' => $session->migrateSuperMoves(self::readOptionalString($params, 'answer'),
                self::readOptionalString($params, 'confirm')),
            'skills.retire' => $session->retireSkill(self::requireInt($params, 'index'), self::readOptionalString($params, 'replacement'),
                self::readOptionalString($params, 'answer'), self::readOptionalString($params, 'confirm')),
            'database.move' => $session->moveDatabaseRecord(
                self::requireString($params, 'category'),
                self::requireInt($params, 'index'),
                in_array($params['direction'] ?? null, ['up', 'down'], true) ? $params['direction'] : throw new InvalidRequest('"direction" must be "up" or "down".'),
            ),
            'database.save' => $session->saveDatabase(self::requireString($params, 'category')),
            'cutscenes.timeline' => $session->describeCutsceneTimeline(self::requireString($params, 'category'), self::requireInt($params, 'index')),
            'cutscenes.presentation' => $session->selectCutscenePresentation(self::requireString($params, 'category'),
                self::requireInt($params, 'index'), self::requireString($params, 'presentation')),
            'cutscenes.separate' => $session->separateCutsceneSequences(self::requireString($params, 'category'), self::requireInt($params, 'index')),
            'cutscenes.stage' => $session->setCutsceneStage(self::requireString($params, 'category'), self::requireInt($params, 'index'),
                is_bool($params['present'] ?? null) ? $params['present'] : throw new InvalidRequest('"present" must be true or false.')),
            'cutscenes.preview' => $session->readCutscenePreview(self::requireString($params, 'category'), self::requireInt($params, 'index'),
                self::requireInt($params, 'frame'), self::requireInt($params, 'width'), self::requireInt($params, 'height'),
                ($params['reducedMotion'] ?? false) === true),
            'cutscenes.cinematicPreview' => $session->startCinematicPreview(self::requireInt($params, 'index'), self::requireInt($params, 'width'),
                self::requireInt($params, 'height'), ($params['play'] ?? false) === true, ($params['keep'] ?? false) === true),
            'cutscenes.cinematicControl' => $session->controlCinematicPreview(self::requireString($params, 'action'),
                is_int($params['seconds'] ?? null) || is_float($params['seconds'] ?? null) ? (float) $params['seconds'] : 0.0,
                is_int($params['delta'] ?? null) ? $params['delta'] : 0),
            'cutscenes.cinematicStop' => $session->stopCinematicPreview(),
            'cutscenes.cinematicScene' => $session->exchangeCinematicScene(self::requireLines($params, 'events'), self::readOptionalString($params, 'sessionId')),
            'cutscenes.cinematicSceneDetach' => $session->detachCinematicScene(),
            'cutscenes.cinematicCapture' => $session->writeCinematicCapture(self::requireInt($params, 'index'),
                self::requireString($params, 'directory'), self::requireInt($params, 'width'), self::requireInt($params, 'height'),
                self::requireNumber($params, 'fps'), self::requireNumber($params, 'readingSeconds'), self::requireNumber($params, 'maxSeconds'),
                self::readOptionalString($params, 'campaignSave')),
            'cutscenes.effectField' => $session->showEffectOnField(self::requireInt($params, 'index'), is_int($params['frame'] ?? null) ? $params['frame'] : 0,
                self::requireInt($params, 'width'), self::requireInt($params, 'height')),
            'cutscenes.effectFieldScene' => $session->exchangeEffectFieldScene(self::requireLines($params, 'events'), self::readOptionalString($params, 'sessionId')),
            'cutscenes.effectFieldClose' => $session->closeEffectField(),
            'cutscenes.effectBattlePreview' => $session->readEffectBattlePreview(self::requireInt($params, 'index'), is_int($params['frame'] ?? null) ? $params['frame'] : 0,
                ($params['reducedMotion'] ?? false) === true,
                EffectPresentation::tryFrom(is_string($params['presentation'] ?? null) ? $params['presentation'] : 'graphical')
                    ?? throw new InvalidRequest('"presentation" must be terminal or graphical.'),
                is_int($params['authoredFrame'] ?? null) ? $params['authoredFrame'] : null,
                is_int($params['binding'] ?? null) ? $params['binding'] : 0,
                ($params['imageRotation'] ?? false) === true,
                isset($params['targetIndex']) ? self::requireInt($params, 'targetIndex') : null,
                ($params['coverageDabs'] ?? false) === true,
                ($params['textureStrip'] ?? false) === true,
                ($params['regionBudget'] ?? false) === true,
                ($params['canvasGroups'] ?? false) === true,
                ($params['clipOpacity'] ?? false) === true,
                ($params['groupColor'] ?? false) === true,
                ($params['indicatorImagePath'] ?? false) === true,
                ($params['groupScale'] ?? false) === true,
                // Composites are composed unless the canvas says it draws none, as the Engine's preview composes them.
                ($params['compositing'] ?? true) !== false,
                ($params['textureStripClip'] ?? false) === true,
                ($params['compositeBudget'] ?? false) === true,
                ($params['imageFlip'] ?? false) === true,
                ($params['imageAlphaFlip'] ?? false) === true,
                ($params['imageTone'] ?? false) === true,
                ($params['imageBottomFade'] ?? false) === true,
                ($params['consumerAdmitsCanvasImages'] ?? false) === true),
            'cutscenes.battlePreview' => $session->readSummonBattlePreview(self::requireInt($params, 'index'), is_int($params['frame'] ?? null) ? $params['frame'] : 0,
                ($params['reducedMotion'] ?? false) === true,
                EffectPresentation::tryFrom(is_string($params['presentation'] ?? null) ? $params['presentation'] : 'graphical')
                    ?? throw new InvalidRequest('"presentation" must be terminal or graphical.'),
                is_int($params['authoredFrame'] ?? null) ? $params['authoredFrame'] : null,
                ($params['consumerAdmitsCanvasImages'] ?? false) === true),
            'references.list' => $session->listReferences(
                is_string($params['map'] ?? null) ? $params['map'] : null,
                self::requireString($params, 'category'),
                is_array($params['record'] ?? null) ? $params['record'] : null,
            ),
            'conditions.grammar' => $session->describeWorldStateGrammar(),
            'conditions.encode' => $session->encodeWorldState(
                self::requireString($params, 'codec'),
                is_array($params['entries'] ?? null) ? $params['entries'] : throw new InvalidRequest('"entries" must be a list.'),
                is_array($params['writeTypes'] ?? null) ? array_values(array_filter($params['writeTypes'], is_string(...))) : null,
            ),
            'battlers.describe' => $session->describeBattlerArt(self::requireString($params, 'side'), self::requireString($params, 'identity')),
            'animations.conversion' => $session->describeAnimationConversion(self::requireInt($params, 'index')),
            'animations.convert' => $session->convertAnimation(
                self::requireInt($params, 'index'),
                self::requireString($params, 'timeline'),
                self::requireString($params, 'cadence'),
                is_int($params['fps'] ?? null) ? $params['fps'] : null,
                self::requireInt($params, 'ticksPerFrame'),
                self::requireInt($params, 'restFrame'),
                is_bool($params['includeFlash'] ?? true) ? ($params['includeFlash'] ?? true) : throw new InvalidRequest('"includeFlash" must be a boolean.'),
                self::readOptionalString($params, 'binding'),
                self::readOptionalString($params, 'answer'),
                self::readOptionalString($params, 'confirm'),
            ),
            'affinities.vocabulary' => $session->describeAffinityVocabulary(),
            'affinities.encode' => $session->encodeAffinities(
                is_array($params['entries'] ?? null) ? $params['entries'] : throw new InvalidRequest('"entries" must be a list.'),
            ),
            'npc.create' => $session->createNpc(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireInt($params, 'x'),
                self::requireInt($params, 'y'),
                is_string($params['name'] ?? null) ? $params['name'] : '',
                self::readOptionalString($params, 'id'),
            ),
            'npc.move' => $session->moveNpc(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireInt($params, 'index'),
                self::requireInt($params, 'x'),
                self::requireInt($params, 'y'),
            ),
            'npc.duplicate' => $session->duplicateNpc(self::requireString($params, 'map'), self::requireInt($params, 'revision'), self::requireInt($params, 'index')),
            'npc.delete' => $session->deleteNpc(self::requireString($params, 'map'), self::requireInt($params, 'revision'), self::requireInt($params, 'index')),
            'npc.assignId' => $session->assignNpcId(self::requireString($params, 'map'), self::requireInt($params, 'revision'), self::requireInt($params, 'index'),
                self::readOptionalString($params, 'id')),
            'npc.read' => $session->readNpc(
                self::requireString($params, 'map'),
                self::requireInt($params, 'index'),
                is_array($params['frame'] ?? []) ? ($params['frame'] ?? []) : throw new InvalidRequest('"frame" must be a list of indexes and keys.'),
            ),
            'npc.apply' => $session->applyNpc(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireInt($params, 'index'),
                is_array($params['key'] ?? null) ? $params['key'] : throw new InvalidRequest('"key" must be the row key npc.read gave.'),
                is_scalar($params['value'] ?? null) ? (string) $params['value'] : throw new InvalidRequest('"value" must be a string, number or boolean.'),
            ),
            'npc.add' => $session->addNpcItem(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireInt($params, 'index'),
                is_array($params['key'] ?? null) ? $params['key'] : throw new InvalidRequest('"key" must be a row key npc.read gave, or {"frame": [...]}.'),
            ),
            'npc.adoptEvent' => $session->adoptEventOnNpc(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireString($params, 'marker'),
                self::readOptionalString($params, 'npc'),
            ),
            'npc.reorder' => $session->moveNpcItem(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireInt($params, 'index'),
                is_array($params['key'] ?? null) ? $params['key'] : throw new InvalidRequest('"key" must be the row key npc.read gave.'),
                self::requireInt($params, 'step'),
            ),
            'npc.remove' => $session->removeNpcItem(
                self::requireString($params, 'map'),
                self::requireInt($params, 'revision'),
                self::requireInt($params, 'index'),
                is_array($params['key'] ?? null) ? $params['key'] : throw new InvalidRequest('"key" must be the row key npc.read gave.'),
            ),
            'history.undo' => $session->undo(),
            'history.redo' => $session->redo(),
            'project.dirty' => ['dirty' => $session->hasUnsavedChanges(), 'unsaved' => $session->listUnsavedChanges()],
            'project.saveAll' => $session->saveAll(),
            'map.validate' => $session->validateMap(self::requireString($params, 'map')),
            'project.validate' => $session->validateProject(array_key_exists('maps', $params) ? self::requireLines($params, 'maps') : null),
            'project.checkCampaignExit' => $session->checkCampaignExit(self::requireString($params, 'save')),
            'changes.begin' => $session->beginChanges(),
            'changes.commit' => $session->commitChanges(
                is_bool($params['relocateSaves'] ?? false) ? ($params['relocateSaves'] ?? false) : throw new InvalidRequest('"relocateSaves" must be a boolean.'),
                is_bool($params['check'] ?? false) ? ($params['check'] ?? false) : throw new InvalidRequest('"check" must be a boolean.'),
            ),
            'changes.cancel' => $session->cancelChanges(),
            'playtest.start' => self::startPlaytest($session, $params),
            'playtest.options' => $session->describePlaytestOptions(),
            'playtest.status' => $session->describePlaytest(),
            'playtest.stop' => $session->stopPlaytest(),
            'battleTest.describe' => $session->describeBattleTest(match (true) {
                ! array_key_exists('battleTest', $params) => null,
                is_array($params['battleTest']) => $params['battleTest'],
                default => throw new InvalidRequest('"battleTest" must be a battle test object.'),
            }),
            'battleTest.apply' => $session->applyBattleTest(is_array($params['battleTest'] ?? null) ? $params['battleTest']
                : throw new InvalidRequest('"battleTest" must be a battle test object.')),
            'battleTest.start' => $session->startBattleTest(array_key_exists('troop', $params) ? self::requireInt($params, 'troop') : null),
            'battleTest.status' => $session->describeBattleTestRun(),
            'battleTest.keepTroops' => $session->addKeptBattleTestTroops(),
            'battleTest.stop' => $session->stopBattleTest(),
            default => throw new InvalidRequest(sprintf('Unknown method "%s".', $method)),
        };
    }

    /** @param array<string, mixed> $response */
    private function write(array $response): void
    {
        fwrite($this->output, json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        fflush($this->output);
    }

    /** @param array<string, mixed> $params */
    private static function requireFootprintId(array $params, string $key): string
    {
        $id = self::requireString($params, $key);
        if (preg_match('/\A[a-z0-9][a-z0-9_-]*\z/', $id) !== 1) {
            throw new InvalidRequest(sprintf('"%s" must be a stable lowercase tileset or piece id.', $key));
        }

        return $id;
    }

    /** @param array<string, mixed> $params @return list<list<int|null>>|null */
    private static function requireFootprint(array $params, string $key): ?array
    {
        if (! array_key_exists($key, $params)) {
            throw new InvalidRequest(sprintf('"%s" must be supplied as footprint rows or null.', $key));
        }
        if ($params[$key] === null) { return null; }
        try {
            $rows = \Ichiloto\Editor\Maps\PhysicalFootprintCodec::decodeRows($params[$key]);

            return \Ichiloto\Editor\Maps\PhysicalFootprintCodec::exportRows($rows);
        } catch (\InvalidArgumentException $error) {
            throw new InvalidRequest(sprintf('"%s": %s', $key, $error->getMessage()), previous: $error);
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return list<int|string>
     */
    private static function requireSelectors(array $params): array
    {
        $selectors = $params['selectors'] ?? null;
        if (! is_array($selectors) || ! array_is_list($selectors) || ! array_all($selectors, static fn(mixed $selector): bool
            => is_int($selector) || is_string($selector))) {
            throw new InvalidRequest('"selectors" must be a list of tile identities and sheet names.');
        }

        return $selectors;
    }

    /**
     * The Engine's tool theme file, as the Engine loaded in this host names
     * it. The file itself is read and validated by whoever draws with it.
     *
     * @throws SessionRefusal When the loaded Engine has no tool theme.
     */
    private static function locateToolTheme(): string
    {
        if (! class_exists(ToolTheme::class)) {
            throw new SessionRefusal(sprintf('The Engine this host loaded has no tool theme (%s). Update the Engine.', ToolTheme::class));
        }

        return realpath(ToolTheme::FILE) ?: ToolTheme::FILE;
    }

    /** @param array<string, mixed> $params */
    private static function requireString(array $params, string $key): string
    {
        return is_string($params[$key] ?? null) ? $params[$key] : throw new InvalidRequest(sprintf('"%s" must be a string.', $key));
    }

    /**
     * A playtest from a cell names its map and cell; one from the title names neither. A renderer, when named, is
     * one the session offers.
     *
     * @param array<string, mixed> $params
     */
    private static function startPlaytest(EditorSession $session, array $params): array
    {
        $start = PlaytestStart::tryFrom(is_string($params['start'] ?? null) ? $params['start'] : PlaytestStart::CELL->value)
            ?? throw new InvalidRequest('"start" must be "cell" or "title".');
        $renderer = $params['renderer'] ?? null;
        if ($renderer !== null && ! is_string($renderer)) {
            throw new InvalidRequest('"renderer" must be a renderer id.');
        }
        if ($start === PlaytestStart::TITLE) {
            return $session->startPlaytest(null, null, null, $start, $renderer);
        }

        return $session->startPlaytest(self::requireString($params, 'map'), self::requireInt($params, 'x'), self::requireInt($params, 'y'), $start, $renderer);
    }

    /** @param array<string, mixed> $params */
    private static function requireInt(array $params, string $key): int
    {
        return is_int($params[$key] ?? null) ? $params[$key] : throw new InvalidRequest(sprintf('"%s" must be an integer.', $key));
    }

    private static function requireArray(array $params, string $key): array
    {
        return is_array($params[$key] ?? null) ? $params[$key] : throw new InvalidRequest(sprintf('"%s" must be structured data.', $key));
    }

    private static function requireNumber(array $params, string $key): float
    {
        $value = $params[$key] ?? null;
        return (is_int($value) || is_float($value)) && is_finite((float) $value)
            ? (float) $value : throw new InvalidRequest(sprintf('"%s" must be a finite number.', $key));
    }

    private static function requireRecipe(array $params): array
    {
        return self::requireFootprint($params, 'expected')
            ?? throw new InvalidRequest('"expected" must be the non-null physical footprint from pieces.list.');
    }

    /** @param array<string, mixed> $params */
    /**
     * A conversion's mapping: terrain kind ids by old plain glyph.
     *
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    private static function requireKindMapping(array $params): array
    {
        $mapping = $params['mapping'] ?? null;
        if (! is_array($mapping) || $mapping === [] || array_is_list($mapping) && count($mapping) > 1
            || ! array_all($mapping, static fn(mixed $kind): bool => is_string($kind))) {
            throw new InvalidRequest('"mapping" must map old glyphs to terrain kind ids, such as {";": "grassland"}.');
        }

        return array_combine(array_map(strval(...), array_keys($mapping)), array_values($mapping));
    }

    /**
     * A rectangle of map cells as [x, y, width, height], when given.
     *
     * @param array<string, mixed> $params
     * @return array{0: int, 1: int, 2: int, 3: int}|null
     */
    private static function readOptionalRegion(array $params): ?array
    {
        $region = $params['region'] ?? null;
        if ($region === null) {
            return null;
        }

        return is_array($region) && array_is_list($region) && count($region) === 4 && array_all($region, static fn(mixed $value): bool => is_int($value))
            ? $region : throw new InvalidRequest('"region" must be [x, y, width, height] in whole cells.');
    }

    /** @param array<string, mixed> $params */
    private static function readOptionalBool(array $params, string $key, bool $default = false): bool
    {
        $value = $params[$key] ?? $default;

        return is_bool($value) ? $value : throw new InvalidRequest(sprintf('"%s" must be a boolean when given.', $key));
    }

    /**
     * A graphical placement's art the map's canvas lays before it is applied, when given:
     * `{piece, from: [x, y], to: [x, y]}`, as `pieces.preview` names it.
     *
     * @param array<string, mixed> $params
     * @return array{piece: string, from: array{0: int, 1: int}, to: array{0: int, 1: int}}|null
     */
    private static function readPieceArt(array $params): ?array
    {
        if (($params['pieceArt'] ?? null) === null) {
            return null;
        }
        $art = self::requireArray($params, 'pieceArt');

        return ['piece' => self::requireString($art, 'piece'), 'from' => self::requireCell($art, 'from'), 'to' => self::requireCell($art, 'to')];
    }

    /**
     * What a piece placement authors: `gameplay` (the default) for the whole
     * piece, `graphical` for its art alone over the footprint the map has.
     *
     * @param array<string, mixed> $params
     */
    private static function readPieceOwnership(array $params): PieceOwnership
    {
        $value = $params['ownership'] ?? PieceOwnership::GAMEPLAY->value;

        return is_string($value) ? PieceOwnership::tryFrom($value) ?? throw new InvalidRequest(sprintf('"ownership" must be one of %s.',
            implode(', ', array_map(static fn(PieceOwnership $case): string => $case->value, PieceOwnership::cases()))))
            : throw new InvalidRequest('"ownership" must be a string when given.');
    }

    /**
     * A list of tile identities.
     *
     * @param array<string, mixed> $params
     * @return list<int>
     */
    private static function requireTileList(array $params): array
    {
        $tiles = $params['tiles'] ?? null;

        return is_array($tiles) && array_is_list($tiles) && array_all($tiles, static fn(mixed $tile): bool => is_int($tile))
            ? $tiles : throw new InvalidRequest('"tiles" must be a list of tile identities.');
    }

    /**
     * A rectangle of tile identities, row by row.
     *
     * @param array<string, mixed> $params
     * @return list<list<int>>
     */
    private static function requireTileRows(array $params): array
    {
        $rows = $params['rows'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || $rows === [] || ! array_all($rows, static fn(mixed $row): bool => is_array($row)
            && array_is_list($row) && $row !== [] && array_all($row, static fn(mixed $tile): bool => is_int($tile)))) {
            throw new InvalidRequest('"rows" must be rows of tile identities.');
        }

        return $rows;
    }

    private static function readOptionalString(array $params, string $key): ?string
    {
        return match (true) {
            ($params[$key] ?? null) === null => null,
            is_string($params[$key]) => $params[$key],
            default => throw new InvalidRequest(sprintf('"%s" must be a string when given.', $key)),
        };
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function requireKey(array $params): array
    {
        return is_array($params['key'] ?? null) ? $params['key'] : throw new InvalidRequest('"key" must be the row key the inspector gave.');
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array{0: int, 1: int}>
     */
    private static function requireCells(array $params): array
    {
        $cells = $params['cells'] ?? null;
        if (! is_array($cells) || ! array_is_list($cells) || ! array_all($cells, static fn(mixed $cell): bool =>
            is_array($cell) && count($cell) === 2 && is_int($cell[0] ?? null) && is_int($cell[1] ?? null))) {
            throw new InvalidRequest('"cells" must be a list of [x, y] integer pairs.');
        }

        return $cells;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<string>
     */
    private static function requireLines(array $params, string $key): array
    {
        $lines = array_key_exists($key, $params) ? $params[$key] : [];
        if (! is_array($lines) || ! array_is_list($lines) || ! array_all($lines, static fn(mixed $line): bool => is_string($line))) {
            throw new InvalidRequest(sprintf('"%s" must be a list of strings.', $key));
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: int, 1: int}
     */
    private static function requireCell(array $params, string $key): array
    {
        $cell = $params[$key] ?? null;

        return is_array($cell) && array_is_list($cell) && count($cell) === 2 && is_int($cell[0]) && is_int($cell[1])
            ? $cell
            : throw new InvalidRequest(sprintf('"%s" must be an [x, y] integer pair.', $key));
    }

    /**
     * A map retirement's landing rectangles, when given: a list of objects, each read by the Engine.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>|null
     */
    private static function readOptionalLandings(array $params): ?array
    {
        $landings = $params['landings'] ?? null;
        if ($landings === null) {
            return null;
        }

        return is_array($landings) && array_is_list($landings) && array_all($landings, static fn(mixed $landing): bool => is_array($landing))
            ? $landings
            : throw new InvalidRequest('"landings" must be a list of {x, y, width, height, to, map?} rectangles when given.');
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private static function requireTileCells(array $params): array
    {
        $cells = $params['cells'] ?? null;
        if (! is_array($cells) || ! array_is_list($cells) || ! array_all($cells, static fn(mixed $cell): bool => is_array($cell) && count($cell) === 3
            && is_int($cell[0] ?? null) && is_int($cell[1] ?? null) && is_int($cell[2] ?? null))) {
            throw new InvalidRequest('"cells" must be a list of [x, y, tile] integer triples.');
        }

        return $cells;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, ?string>
     */
    private static function readChoices(array $params): array
    {
        $choices = $params['choices'] ?? [];
        if (! is_array($choices) || ! array_all($choices, static fn(mixed $choice): bool => is_string($choice) || $choice === null)) {
            throw new InvalidRequest('"choices" must map glyphs to a role key or null.');
        }

        return $choices;
    }

    /**
     * The role key the author chose for each tile that could stand for
     * several glyphs, by tile entry. A tile that stands for a glyph always
     * takes one, so there is no answer for none.
     *
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    private static function readTileChoices(array $params): array
    {
        $choices = $params['choices'] ?? [];
        if (! is_array($choices) || ! array_all($choices, static fn(mixed $choice): bool => is_string($choice))) {
            throw new InvalidRequest('"choices" must map tiles to a role key.');
        }

        return array_combine(array_map(strval(...), array_keys($choices)), $choices);
    }
}
