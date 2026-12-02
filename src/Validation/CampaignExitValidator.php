<?php

declare(strict_types=1);

namespace Ichiloto\Editor\Validation;

use Ichiloto\Editor\Cutscenes\Preview\PreviewField;
use Ichiloto\Editor\ProjectWorkspace;
use Ichiloto\Engine\Field\Reachability\NpcEgressReport;
use Ichiloto\Engine\Field\Reachability\NpcEgressStatus;
use InvalidArgumentException;
use RuntimeException;

/** Runs the Engine's walking check for the cast and landing in one explicitly selected save. */
final class CampaignExitValidator
{
    /** @return list<Issue> */
    public function validate(ProjectWorkspace $workspace, string $save): array
    {
        return $this->analyze($workspace, $save)['issues'];
    }

    /**
     * @return array{map: string, origin: array{int, int}, status: string, examinedArrangements: int,
     *     witness: list<array{id: ?string, name: string, x: int, y: int}>, issues: list<array<string, mixed>>}
     */
    public function describe(ProjectWorkspace $workspace, string $save): array
    {
        ['map' => $map, 'origin' => $origin, 'report' => $report, 'issues' => $issues] = $this->analyze($workspace, $save);

        return [
            'map' => $map,
            'origin' => $origin,
            'status' => $report->status->value,
            'examinedArrangements' => $report->examinedArrangements,
            'witness' => $report->witness,
            'issues' => array_map(static fn(Issue $issue): array => $issue->describe(), $issues),
        ];
    }

    /** @return array{map: string, origin: array{int, int}, report: NpcEgressReport, issues: list<Issue>} */
    private function analyze(ProjectWorkspace $workspace, string $save): array
    {
        $path = realpath($save);
        if ($path === false || !is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('Choose a readable campaign save to check.');
        }
        if ($workspace->hasUnsavedChanges()) {
            throw new InvalidArgumentException('Save or undo the pending map edits before checking a campaign save.');
        }

        $field = PreviewField::openSavedCampaign($workspace->projectRoot, $path, 60, 18, static fn(): float => 0.0);
        try {
            $mapId = $field->getCampaignMapId();
            $player = $field->scene->player;
            if ($mapId === null || $player === null || $field->mapFailure !== null) {
                throw new RuntimeException('The saved field could not be checked. ' . ($field->mapFailure ?? 'It has no loaded map.'));
            }
            $origin = [(int) $player->position->x, (int) $player->position->y];
            $report = $field->analyzeNpcEgress();
        } finally {
            $field->dispose();
        }

        $details = match ($report->status) {
            NpcEgressStatus::CLEAR => null,
            NpcEgressStatus::NO_INITIAL_EXIT => [
                'No authored transfer or edge exit can be reached on foot from the selected save at (%d, %d).',
                'Check how the player leaves this map in this story state.',
                'reachability.saved_exit',
            ],
            NpcEgressStatus::SEARCH_LIMIT => [
                'The check could not determine whether NPC movement can cut off every walk to an authored exit from (%d, %d).',
                'Check the walking areas in this saved scene.',
                'reachability.saved_exit_search_limit',
            ],
            NpcEgressStatus::CAN_BLOCK_EXIT => [
                'NPC movement can cut off every walk to an authored exit from the selected save at (%d, %d).',
                'Check the walking areas and keep a route to an exit clear.',
                'reachability.saved_exit_npc_block',
            ],
        };
        $issues = [];
        if ($details !== null) {
            [$message, $hint, $code] = $details;
            $issues[] = new Issue(Severity::WARNING, $mapId, sprintf($message, ...$origin), $hint, $code, $mapId, [$origin]);
        }

        return ['map' => $mapId, 'origin' => $origin, 'report' => $report, 'issues' => $issues];
    }
}
