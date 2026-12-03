<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

function makeDomainPolicyCheckFixture(): string
{
    $root = sys_get_temp_dir().'/secpal-domain-policy-check-'.Str::uuid();

    mkdir($root, 0777, true);

    return $root;
}

function unapprovedSecPalSubdomain(): string
{
    return 'unapproved.'.'sec'.'pal.app';
}

function runDomainPolicyCheck(string $root): array
{
    if (! function_exists('proc_open')) {
        test()->markTestSkipped('proc_open is required for domain policy check coverage.');
    }

    Process::path($root)->run(['git', 'init', '--quiet'])->throw();
    Process::path($root)->run(['git', 'add', '--all'])->throw();

    $process = proc_open(
        ['bash', base_path('scripts/check-domains.sh')],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        $root,
        ['LC_ALL' => 'C'],
    );

    expect($process)->toBeResource();

    fclose($pipes[0]);

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);

    fclose($pipes[1]);
    fclose($pipes[2]);

    return [
        'exit_code' => proc_close($process),
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

test('domain policy check rejects an unapproved subdomain', function (): void {
    $root = makeDomainPolicyCheckFixture();

    try {
        $host = unapprovedSecPalSubdomain();
        file_put_contents($root.'/README.md', 'https://'.$host.'/releases');

        $result = runDomainPolicyCheck($root);

        expect($result['exit_code'])->toBe(1)
            ->and($result['stdout'])->toContain('Domain Policy Check FAILED')
            ->and($result['stdout'])->toContain($host);
    } finally {
        File::deleteDirectory($root);
    }
});

test('domain policy check rejects an unapproved subdomain beside an allowed host', function (): void {
    $root = makeDomainPolicyCheckFixture();

    try {
        $host = unapprovedSecPalSubdomain();
        file_put_contents($root.'/README.md', 'https://secpal.app https://'.$host.'/releases; see scripts/check-domains.sh');

        $result = runDomainPolicyCheck($root);

        expect($result['exit_code'])->toBe(1)
            ->and($result['stdout'])->toContain($host);
    } finally {
        File::deleteDirectory($root);
    }
});

test('domain policy checks the full hostname of an unapproved lookalike', function (string $host): void {
    $root = makeDomainPolicyCheckFixture();

    try {
        file_put_contents($root.'/README.md', 'https://'.$host.'/status');

        $result = runDomainPolicyCheck($root);

        expect($result['exit_code'])->toBe(1)
            ->and($result['stdout'])->toContain($host);
    } finally {
        File::deleteDirectory($root);
    }
})->with([
    'different label' => ['not'.'sec'.'pal.app'],
    'unapproved suffix' => ['app.secpal.dev'.'.evil.example'],
]);

test('domain policy check allows active SecPal hosts', function (): void {
    $root = makeDomainPolicyCheckFixture();

    try {
        file_put_contents($root.'/README.md', 'https://api.secpal.dev/health');

        $result = runDomainPolicyCheck($root);

        expect($result['exit_code'])->toBe(0)
            ->and($result['stdout'])->toContain('Domain Policy Check PASSED');
    } finally {
        File::deleteDirectory($root);
    }
});

test('domain validation checks tracked source without scanning ignored qualification evidence', function (): void {
    $root = makeDomainPolicyCheckFixture();

    try {
        file_put_contents($root.'/README.md', 'https://api.secpal.dev/health');
        file_put_contents($root.'/.gitignore', ".context/\n");
        mkdir($root.'/.context');
        file_put_contents($root.'/.context/history.md', 'https://'.unapprovedSecPalSubdomain().'/historical-evidence');

        expect(runDomainPolicyCheck($root)['exit_code'])->toBe(0);

        Process::path($root)->run(['git', 'add', '--force', '.context/history.md'])->throw();

        expect(runDomainPolicyCheck($root)['exit_code'])->toBe(1);
    } finally {
        File::deleteDirectory($root);
    }
});
