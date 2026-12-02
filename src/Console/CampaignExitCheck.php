<?php

declare(strict_types=1);

namespace Ichiloto\Editor\Console;

use RuntimeException;

/**
 * Checks a campaign in its own PHP process. A loaded project can use the
 * same class names as a previously opened project, and PHP retains classes
 * for the life of the graphical Editor's session host.
 */
final class CampaignExitCheck
{
    /** @return array<string, mixed> */
    public static function run(string $projectRoot, string $save): array
    {
        $console = ConsoleBinary::discover(projectRoot: $projectRoot)->path;
        $diagnostics = tmpfile();
        if ($diagnostics === false) {
            throw new RuntimeException('Could not open the campaign check diagnostics.');
        }

        try {
            $process = @proc_open(
                [PHP_BINARY, $console, 'edit:check-campaign-exit', '--no-interaction', '--', $save],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $diagnostics],
                $pipes,
                $projectRoot,
            );
            if (! is_resource($process)) {
                throw new RuntimeException('The campaign check could not start.');
            }
            fclose($pipes[0]);
            try {
                $output = (string) stream_get_contents($pipes[1]);
            } finally {
                fclose($pipes[1]);
                $exit = proc_close($process);
            }
            rewind($diagnostics);
            $reason = trim((string) stream_get_contents($diagnostics, 8192));
        } finally {
            fclose($diagnostics);
        }

        $report = json_decode($output, true);
        if ($exit !== 0 || ! is_array($report) || ($report['schema'] ?? null) !== 'ichiloto.campaign-exit/1'
            || ! is_array($report['result'] ?? null)) {
            throw new RuntimeException($reason !== '' ? $reason : 'The Console did not return a campaign exit report.');
        }

        return $report['result'];
    }
}
