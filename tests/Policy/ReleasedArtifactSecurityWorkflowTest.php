<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/** @return array<string, mixed> */
function releasedArtifactWorkflow(): array
{
    $path = dirname(__DIR__, 2).'/.github/workflows/released-artifact-security.yml';
    expect(is_file($path))->toBeTrue('Missing released-artifact monitoring adoption.');

    return Yaml::parseFile($path);
}

/** @return array{int, array<string, string>} */
function selectReleasedArtifact(array $workflow, array $request): array
{
    $job = $workflow['jobs']['subject'];
    $step = array_values(array_filter($job['steps'], fn (array $step): bool => ($step['id'] ?? '') === 'subject'))[0];
    $output = tempnam(sys_get_temp_dir(), 'api-monitor-');
    $env = array_merge($job['env'], [
        'GITHUB_REPOSITORY' => 'SecPal/api',
        'GITHUB_REF' => 'refs/heads/main',
        'GITHUB_REF_PROTECTED' => 'true',
        'EVENT' => 'workflow_dispatch',
        'SCHEDULE' => '',
        'PLATFORM' => 'linux/amd64',
        'COMPONENT' => 'php-fpm',
        'INDEX_DIGEST' => '',
        'GITHUB_OUTPUT' => $output,
    ], $request);

    try {
        $process = new Process(['python3', '-I', '-c', $step['run']], dirname(__DIR__, 2), $env);
        $process->run();

        return [$process->getExitCode(), array_column(array_map(
            fn (string $line): array => explode('=', $line, 2),
            file($output, FILE_IGNORE_NEW_LINES),
        ), 1, 0)];
    } finally {
        unlink($output);
    }
}

it('uses the pinned read-only scanner without issue delivery', function (): void {
    $workflow = releasedArtifactWorkflow();
    $subject = $workflow['jobs']['subject'];
    $scan = $workflow['jobs']['reevaluate'];
    $release = json_decode($subject['env']['MONITORING_SUBJECTS'], true, 512, JSON_THROW_ON_ERROR)['installed'];

    expect($workflow['permissions'])->toBe([])
        ->and(array_keys($workflow['on']))->toBe(['schedule', 'workflow_dispatch'])
        ->and(array_keys($workflow['on']['workflow_dispatch']['inputs']))->toBe(['component', 'platform', 'index-digest'])
        ->and(array_keys($workflow['jobs']))->toBe(['subject', 'reevaluate'])
        ->and($subject['permissions'])->toBe([])
        ->and($scan['uses'])->toMatch('/^SecPal\/\.github\/\.github\/workflows\/reusable-vulnerability-reevaluation\.yml@[a-f0-9]{40}$/')
        ->and($scan['needs'])->toBe('subject')
        ->and($scan['permissions'])->toBe(['attestations' => 'read', 'contents' => 'read', 'packages' => 'read'])
        ->and($scan['with']['artifact-repository'])->toBe('ghcr.io/secpal/api')
        ->and($scan['with']['publisher-repository'])->toBe('SecPal/api')
        ->and($scan['with']['publisher-workflow'])->toBe('SecPal/api/.github/workflows/publish-container.yml')
        ->and($scan['with'])->not->toHaveKey('triage')
        ->and($scan)->not->toHaveKeys(['steps', 'secrets', 'continue-on-error', 'strategy', 'if'])
        ->and(array_keys($release['components']))->toBe(['php-fpm', 'nginx'])
        ->and($release['reference'])->toMatch('/^ghcr\.io\/secpal\/api@sha256:[a-f0-9]{64}$/')
        ->and($release['publisher-workflow-sha'])->toMatch('/^[a-f0-9]{40}$/');

    foreach (['index-digest', 'platform-digest', 'platform', 'syft-spdx-artifact', 'publisher-workflow-sha'] as $input) {
        expect($scan['with'][$input])->toBe('${{ needs.subject.outputs.'.$input.' }}');
    }
    foreach ($release['components'] as $component) {
        expect(array_keys($component['platforms']))->toBe(['linux/amd64', 'linux/arm64'])
            ->and($component['index-digest'])->toMatch('/^sha256:[a-f0-9]{64}$/');
        foreach ($component['platforms'] as $platform) {
            expect($platform['platform-digest'])->toMatch('/^sha256:[a-f0-9]{64}$/')
                ->and($platform['syft-spdx-artifact'])->toMatch('/^ghcr\.io\/secpal\/api@sha256:[a-f0-9]{64}$/');
        }
    }
});

it('schedules the installed pair and supports exact historical incident digests', function (): void {
    $workflow = releasedArtifactWorkflow();
    $environment = $workflow['jobs']['subject']['env'];
    $releases = json_decode($environment['MONITORING_SUBJECTS'], true, 512, JSON_THROW_ON_ERROR);
    $current = $releases['installed'];
    $incident = json_decode($environment['INCIDENT_SUBJECTS'], true, 512, JSON_THROW_ON_ERROR);
    expect(array_keys($releases))->toBe(['installed']);
    expect($current['reference'])->toBe('ghcr.io/secpal/api@sha256:9afce6dbd3bbefcf13168f8668a79a5f9656242c7abf0e0eb33bc84c05f84e44')
        ->and($incident['production']['reference'])->toBe('ghcr.io/secpal/api@sha256:e278d615aecdbc37e03af74fe6f7ca862989403fe075edea1edbcdc2e8316ef6');
    $scheduled = [];
    $expected = [];

    foreach ($workflow['on']['schedule'] as $schedule) {
        expect($schedule['cron'])->toMatch('/^[0-9]+ [0-9]+ \\* \\* \\*$/');
        [$exit, $selected] = selectReleasedArtifact($workflow, ['EVENT' => 'schedule', 'SCHEDULE' => $schedule['cron'], 'PLATFORM' => '', 'COMPONENT' => '']);
        expect($exit)->toBe(0);
        $scheduled[] = $selected['platform-digest'];
    }

    foreach ([...$releases, ...$incident] as $release) {
        foreach ($release['components'] as $name => $component) {
            foreach ($component['platforms'] as $platform => $subject) {
                if ($release === $current) {
                    $expected[] = $subject['platform-digest'];
                } else {
                    expect($subject)->not->toHaveKey('schedule');
                }
                $indexes = $release === $current ? ['', $component['index-digest']] : [$component['index-digest']];
                foreach ($indexes as $index) {
                    [$exit, $selected] = selectReleasedArtifact($workflow, ['COMPONENT' => $name, 'PLATFORM' => $platform, 'INDEX_DIGEST' => $index]);
                    expect($exit)->toBe(0)
                        ->and($selected)->toBe([
                            'index-digest' => $component['index-digest'],
                            'platform' => $platform,
                            'platform-digest' => $subject['platform-digest'],
                            'syft-spdx-artifact' => $subject['syft-spdx-artifact'],
                            'publisher-workflow-sha' => $release['publisher-workflow-sha'],
                        ]);
                }
                $other = $release['components'][$name === 'php-fpm' ? 'nginx' : 'php-fpm'];
                [$exit, $selected] = selectReleasedArtifact($workflow, ['COMPONENT' => $name, 'PLATFORM' => $platform, 'INDEX_DIGEST' => $other['index-digest']]);
                expect($exit)->not->toBe(0)->and($selected)->toBe([]);
            }
        }
    }
    expect($scheduled)->toBe($expected)->toHaveCount(4);
});

it('rejects candidates and unsupported monitoring contexts before scanning', function (array $request): void {
    [$exit, $selected] = selectReleasedArtifact(releasedArtifactWorkflow(), $request);
    expect($exit)->not->toBe(0)->and($selected)->toBe([]);
})->with([
    'retired consumer FPM' => [['INDEX_DIGEST' => 'sha256:e6bd9bb7608298e2d4ac807883cbb378d58134025a9b5e8dbec88af919112024']],
    'retired release Nginx' => [['COMPONENT' => 'nginx', 'INDEX_DIGEST' => 'sha256:b7bf2e04b178fdde287daac4ac41331f2728385b18372b98ecef0ddd2dc750b4']],
    'unreviewed index' => [['INDEX_DIGEST' => 'sha256:'.str_repeat('a', 64)]],
    'moving tag' => [['INDEX_DIGEST' => 'latest']],
    'wrong component' => [['COMPONENT' => 'legacy']],
    'missing component' => [['COMPONENT' => '']],
    'wrong platform' => [['PLATFORM' => 'linux/s390x']],
    'missing platform' => [['PLATFORM' => '']],
    'historical schedule' => [['EVENT' => 'schedule', 'SCHEDULE' => '17 11 * * *', 'PLATFORM' => '', 'COMPONENT' => '']],
    'unknown schedule' => [['EVENT' => 'schedule', 'SCHEDULE' => '* * * * *', 'PLATFORM' => '']],
    'wrong repository' => [['GITHUB_REPOSITORY' => 'Other/api']],
    'unprotected branch' => [['GITHUB_REF_PROTECTED' => 'false']],
    'wrong source ref' => [['GITHUB_REF' => 'refs/heads/topic']],
    'unsupported event' => [['EVENT' => 'pull_request']],
]);
