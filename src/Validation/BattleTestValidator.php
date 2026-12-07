<?php

declare(strict_types=1);

namespace Ichiloto\Editor\Validation;

use Ichiloto\Editor\Database\EngineDataBootstrap;
use Ichiloto\Editor\Database\ReferenceCatalog;
use Ichiloto\Editor\ProjectDirectoryContext;
use Ichiloto\Editor\ProjectWorkspace;
use Ichiloto\Engine\Cutscenes\Summons\SummonCutsceneLibrary;
use Ichiloto\Engine\Exceptions\UnresolvedSaveReferenceException;
use Ichiloto\Engine\Scenes\Arena\ProjectBattleTest;
use Ichiloto\Engine\Util\Config\ConfigStore;
use Ichiloto\Engine\Util\Stores\ItemStore;
use InvalidArgumentException;
use Throwable;

/**
 * Checks the battle test a project keeps in system data (the Engine's
 * ProjectBattleTest), by the Engine's own reading and problems: an entry
 * it would not read, a troop the project does not have, an arena the battle
 * presentation does not declare, an encounter terrain none of the project's
 * tilesets meet, and a party it could not build. Test
 * settings only: normal play never reads them, so these are warnings; a
 * battle test with such a problem refuses to start until it is fixed.
 */
final class BattleTestValidator
{
    private const string WHERE = 'assets/Data/system.php: Battle Test';

    /** @return Issue[] */
    public function validate(ProjectWorkspace $workspace): array
    {
        $system = $workspace->getRecordDatabase('system')?->getRecordByIndex(0);
        $entry = $system?->get(ProjectBattleTest::SYSTEM_KEY);
        if ($entry === null) {
            return [];
        }
        try {
            $test = ProjectBattleTest::fromArray(is_array($entry) ? $entry : throw new InvalidArgumentException('it is not an entry.'));
        } catch (InvalidArgumentException $invalid) {
            return [Issue::warning(self::WHERE, 'The battle test cannot be read: ' . $invalid->getMessage(),
                'Set it again from the Battle Test dialog, or remove it to use the starting party.')];
        }

        $issues = [];
        $troops = array_map(static fn($record): string => trim(strval($record->get('name'))),
            $workspace->getRecordDatabase('troops')?->getRecords() ?? []);
        if ($test->troop !== null && !in_array(strtolower($test->troop), array_map(strtolower(...), $troops), true)) {
            $issues[] = Issue::warning(self::WHERE, sprintf('The battle test troop %s is not among the troops.', $test->troop),
                'Choose one of the project\'s troops.');
        }
        $arena = $test->setup?->arena ?? $test->arena;
        if ($arena !== null) {
            try {
                $arenas = $workspace->catalogs->loadBattlePresentation()?->getArenaChoices() ?? [];
            } catch (Throwable) {
                $arenas = null;
            }
            if ($arenas !== null && !array_key_exists($arena, $arenas)) {
                $issues[] = Issue::warning(self::WHERE, sprintf('The battle test arena %s is not one the battle presentation declares.', $arena),
                    'Choose one of its arenas, or none for its default.');
            }
        }
        $terrain = $test->setup?->terrain ?? $test->terrain;
        if ($terrain !== null && !in_array($terrain, new ReferenceCatalog($workspace)->valuesFor(ReferenceCatalog::ENCOUNTER_TERRAINS), true)) {
            $issues[] = Issue::warning(self::WHERE, sprintf('The battle test terrain %s is not an encounter terrain the project\'s tilesets meet.', $terrain),
                'Choose one of their encounter terrains, or none for the arena\'s own background.');
        }
        if ($test->setup === null && !isset($test->inventory)) {
            return $issues;
        }

        return [...$issues, ...ProjectDirectoryContext::run($workspace->projectRoot, static function () use ($workspace, $test): array {
            EngineDataBootstrap::ensure($workspace->projectRoot);
            $items = ConfigStore::has(ItemStore::class) ? ConfigStore::get(ItemStore::class) : null;
            if (!$items instanceof ItemStore) {
                return [];
            }
            $skills = $workspace->loadSkillCatalog();
            $actors = $workspace->actorDatabase->createActorStore($skills);
            $starting = $workspace->getSystemField('startingParty');
            try {
                $setup = $test->createSetup($actors, is_array($starting) ? array_values($starting) : []);
                $problems = $setup->getProblems($actors, $items, $skills,
                    new SummonCutsceneLibrary($workspace->projectRoot . '/assets/Cutscenes/Summons'));
            } catch (InvalidArgumentException|UnresolvedSaveReferenceException $invalid) {
                $problems = [$invalid->getMessage()];
            }

            return array_map(static fn(string $problem): Issue => Issue::warning(self::WHERE, $problem,
                'Fix the Battle Test setup; the battle test will not start until it can be set up.'), $problems);
        })];
    }
}
