<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

use Symfony\Component\Yaml\Yaml;

it('does not use the Laravel database test case', function (): void {
    expect($this)->not->toBeInstanceOf(Tests\TestCase::class);
});

function containerPublishingWorkflowPath(): string
{
    return dirname(__DIR__, 2).'/.github/workflows/publish-container.yml';
}

/** @return list<string> */
function containerPublishingWorkflowFiles(): array
{
    $root = dirname(__DIR__, 2);
    $files = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root.'/.github/workflows', FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && ! $file->isLink()) {
            $files[] = $file->getPathname();
        }
    }

    sort($files);

    return $files;
}

/** @param array<array-key, mixed> $node
 * @return list<string>
 */
function containerPublishingWorkflowRunCommands(array $node): array
{
    $commands = [];

    foreach ($node as $key => $value) {
        if ($key === 'run' && is_string($value)) {
            $commands[] = $value;
        }

        if (is_array($value)) {
            array_push($commands, ...containerPublishingWorkflowRunCommands($value));
        }
    }

    return $commands;
}

/** @return array<array-key, mixed> */
function containerPublishingParsedWorkflowFile(string $workflowFile): array
{
    $source = (string) file_get_contents($workflowFile);
    $source = preg_replace('/^---\h*$/m', '', $source, 1) ?? $source;
    $workflow = Yaml::parse($source);

    expect($workflow)->toBeArray();

    return $workflow;
}

/** @return list<string> */
function containerPublishingInvokedRepositoryScripts(): array
{
    $root = dirname(__DIR__, 2);
    $scripts = [];

    foreach (containerPublishingWorkflowFiles() as $workflowFile) {
        $workflow = containerPublishingParsedWorkflowFile($workflowFile);

        foreach (containerPublishingWorkflowRunCommands($workflow) as $command) {
            preg_match_all(
                '~(?<![\w./-])(?:\./)?(?:[\w.-]+/)+[\w.-]+\.(?:php|py|sh)\b~',
                $command,
                $matches,
            );

            foreach ($matches[0] as $path) {
                $absolutePath = $root.'/'.ltrim($path, './');

                if (is_file($absolutePath) && ! is_link($absolutePath)) {
                    $scripts[] = $absolutePath;
                }
            }
        }
    }

    $scripts = array_values(array_unique($scripts));
    sort($scripts);

    return $scripts;
}

/** @return list<string> */
function containerPublishingAutomationFiles(): array
{
    $root = dirname(__DIR__, 2);
    $files = containerPublishingWorkflowFiles();
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root.'/scripts', FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && ! $file->isLink()) {
            $files[] = $file->getPathname();
        }
    }

    array_push($files, ...containerPublishingInvokedRepositoryScripts());
    $files = array_values(array_unique($files));
    sort($files);

    return $files;
}

/** @return array<string, mixed> */
function containerPublishingWorkflow(): array
{
    $workflow = Yaml::parseFile(containerPublishingWorkflowPath());

    expect($workflow)->toBeArray();

    return $workflow;
}

/** @param array<string, mixed> $job */
function containerPublishingRunScripts(array $job): string
{
    return implode("\n", array_map(
        static fn (array $step): string => (string) ($step['run'] ?? ''),
        $job['steps'],
    ));
}

/** @return list<string> */
function containerPublishingActionNames(array $workflow): array
{
    $names = [];

    foreach ($workflow['jobs'] as $job) {
        foreach ($job['steps'] ?? [] as $step) {
            if (isset($step['uses'])) {
                $names[] = explode('@', $step['uses'], 2)[0];
            }
        }
    }

    return $names;
}

function containerPublishingForbiddenCommandPattern(): string
{
    return '/(?:\bdocker\h+(?:[a-z-]+\h+)*prune\b|\bdocker\h+(?:push|manifest\h+push|buildx\h+(?:(?:build|bake)\b[^\r\n]*(?:--push\b|(?:--output|-o)(?:=|\h+)type=registry\b)|imagetools\h+create))\b|\b(?:oras|podman)\h+(?:push|cp|copy)\b|\bcrane\h+(?:push|copy)\b|\bskopeo\h+(?:copy|sync)\b|\bregctl\h+(?:image|manifest)\h+(?:copy|put)\b|\bcurl\b[^\r\n]*(?:(?:-X|--request)\h*(?:PUT|POST|PATCH|DELETE)\b|(?:-T|--upload-file|--form|-F)\b))/i';
}

function containerPublishingForbiddenDeletionPattern(): string
{
    return '/(?:\bdocker\h+buildx\h+imagetools\h+rm\b|\boras\h+manifest\h+delete\b|\bcrane\h+delete\b|\bskopeo\h+delete\b|\bregctl\h+(?:(?:image|manifest)\h+(?:delete|rm)|tag\h+rm)\b)/i';
}

function containerPublishingWithoutShellComment(string $command): string
{
    $inSingleQuote = false;
    $inDoubleQuote = false;
    $escaped = false;

    for ($offset = 0, $length = strlen($command); $offset < $length; $offset++) {
        $character = $command[$offset];

        if ($escaped) {
            $escaped = false;

            continue;
        }

        if ($character === '\\' && ! $inSingleQuote) {
            $escaped = true;

            continue;
        }

        if ($character === "'" && ! $inDoubleQuote) {
            $inSingleQuote = ! $inSingleQuote;

            continue;
        }

        if ($character === '"' && ! $inSingleQuote) {
            $inDoubleQuote = ! $inDoubleQuote;

            continue;
        }

        if ($character === '#'
            && ! $inSingleQuote
            && ! $inDoubleQuote
            && ($offset === 0 || str_contains(" \t", $command[$offset - 1]))) {
            return rtrim(substr($command, 0, $offset));
        }
    }

    return $command;
}

function containerPublishingContainsForbiddenDeletion(string $source): bool
{
    $normalized = preg_replace('/\\\\\r?\n\h*/', ' ', $source);
    $commands = preg_split('/\r?\n|&&|\|\||;/', $normalized ?? $source);

    foreach ($commands ?: [] as $command) {
        $command = containerPublishingWithoutShellComment($command);

        if (preg_match(containerPublishingForbiddenDeletionPattern(), $command) === 1) {
            return true;
        }

        if (preg_match('/\bgh\h+api\b/i', $command) !== 1) {
            continue;
        }

        if (preg_match(
            '/\bgh\h+api\b.*?(?:-X(?:=|\h*)|--method(?:=|\h+))DELETE\b/i',
            $command,
        ) === 1) {
            return true;
        }

        if (preg_match(
            '/\bgh\h+api\b.*?\bgraphql\b.*?\bdeletePackageVersion\b/i',
            $command,
        ) === 1) {
            return true;
        }
    }

    return false;
}

function secPalApiImageReferenceIsCanonical(string $reference): bool
{
    return preg_match('/\Aghcr\.io\/secpal\/api@sha256:[0-9a-f]{64}\z/', $reference) === 1;
}

it('gates official publication on source security and native validation', function (): void {
    $w = containerPublishingWorkflow();
    expect(array_keys($w['on']))->toBe(['workflow_dispatch', 'push'])
        ->and($w['on']['push'])->toBe(['branches' => ['main', 'security/deployment-93-openssl-composer-native']])
        ->and($w['jobs']['prepare']['if'])->toBe(
            "github.event_name == 'workflow_dispatch' && github.repository == 'SecPal/api' && "
            ."github.ref == 'refs/heads/main' && github.ref_protected",
        )
        ->and($w['on']['workflow_dispatch'])->toBeNull()
        ->and($w['permissions'])->toBe([])
        ->and($w['jobs']['repository-security']['uses'])->toBe('./.github/workflows/reusable-repository-security.yml')
        ->and($w['jobs']['build']['needs'])->toBe(['repository-security'])
        ->and($w['jobs']['build']['uses'])->toBe('./.github/workflows/container-image.yml')
        ->and($w['jobs']['prepare']['needs'])->toBe(['build', 'repository-security'])
        ->and($w['jobs']['accept']['needs'])->toBe(['prepare', 'attest', 'verify', 'scan', 'repository-security']);
    expect($w['jobs']['repository-security']['permissions'])->toBe(['contents' => 'read'])
        ->and($w['jobs']['build']['permissions'])->toBe(['contents' => 'read', 'actions' => 'read']);
    foreach (['verify', 'scan'] as $job) {
        expect($w['jobs'][$job]['permissions'])->toBe([
            'contents' => 'read', 'packages' => 'read', 'attestations' => 'read',
        ]);
    }
    foreach (['attest', 'accept'] as $job) {
        $expected = ['contents' => 'read'];
        if ($job === 'accept') {
            $expected['actions'] = 'read';
        }
        $expected += ['packages' => 'write', 'attestations' => 'write', 'id-token' => 'write'];
        expect($w['jobs'][$job]['permissions'])->toBe($expected);
    }
});

it('attests exact candidate evidence without registry write authority', function (): void {
    $candidate = containerPublishingWorkflow()['jobs']['candidate'];
    expect($candidate['needs'])->toBe(['build', 'repository-security'])
        ->and(preg_replace('/\s+/', ' ', $candidate['if']))->toBe(
            "github.repository == 'SecPal/api' && github.ref_protected && (github.ref == 'refs/heads/main' || "
            ."(github.ref == 'refs/heads/security/deployment-93-openssl-composer-native' && github.event_name == 'push'))",
        )
        ->and($candidate['permissions'])->toBe([
            'contents' => 'read', 'actions' => 'read', 'attestations' => 'write', 'id-token' => 'write',
        ]);
    $bind = collect($candidate['steps'])->firstWhere('name', 'Bind exact source and qualification');
    expect($bind['env']['QUALIFICATION_ATTEMPT'])->toBe('${{ needs.build.outputs.pre-registry-attempt }}')
        ->and($bind['run'])->toContain(
            'scripts/container-publisher.py source-security', '--arg attempt "$QUALIFICATION_ATTEMPT"',
            'scripts/container-publisher.py observe-unpublished-runtime-scans',
        );
    $sign = collect($candidate['steps'])->firstWhere('id', 'attestation');
    expect($sign['uses'])->toStartWith('actions/attest@')
        ->and($sign['with']['push-to-registry'])->toBeFalse()
        ->and($sign['with']['create-storage-record'])->toBeFalse()
        ->and($sign['with']['subject-path'])->toContain(
            'unpublished-runtime-pair.json', 'source-security.json',
            'php-fpm/amd64/evaluation.json', 'php-fpm/arm64/evaluation.json',
            'nginx/amd64/evaluation.json', 'nginx/arm64/evaluation.json',
        );
});

it('binds the hotfix receipt to the independent protected scope signer', function (): void {
    $scope = containerPublishingWorkflow()['jobs']['hotfix-scope'];
    expect($scope['needs'])->toBe('candidate')
        ->and($scope['if'])->toBe(
            "github.repository == 'SecPal/api' && github.event_name == 'push' && "
            ."github.ref == 'refs/heads/security/deployment-93-openssl-composer-native' && github.ref_protected",
        )
        ->and($scope['uses'])->toBe(
            'SecPal/deployment/.github/workflows/attest-api93-hotfix-scope.yml@e9892dcf0841cd7d6f3e54447eed922576c3ca09',
        )
        ->and($scope['permissions'])->toBe([
            'contents' => 'read', 'actions' => 'read', 'attestations' => 'write', 'id-token' => 'write',
        ]);
});

it('refreshes source evidence on the pristine checkout before materializing publisher inputs', function (): void {
    $steps = containerPublishingWorkflow()['jobs']['scan']['steps'];

    expect($steps[0]['name'])->toBe('Checkout exact publisher source')
        ->and($steps[1]['id'] ?? null)->toBe('source-scan')
        ->and($steps[1]['uses'] ?? '')->toStartWith('SecPal/.github/.github/actions/trivy-repository-scan@')
        ->and($steps[2]['name'])->toBe('Read refreshed source evidence')
        ->and($steps[3]['name'])->toBe('Require fresh CLEAN source evidence');
});

it('uses immutable v4 code and separately authenticated decision data', function (): void {
    $root = dirname(__DIR__, 2);
    $publisher = containerPublishingWorkflow();
    $native = Yaml::parseFile($root.'/.github/workflows/container-image.yml');
    $references = [];

    foreach ([$publisher['jobs']['prepare'], $publisher['jobs']['accept'], $native['jobs']['validate']] as $job) {
        $checkouts = array_values(array_filter($job['steps'], static fn (array $step): bool => ($step['with']['path'] ?? null) === '.context/publisher-governance'));
        expect($checkouts)->toHaveCount(1)
            ->and($checkouts[0]['with']['repository'])->toBe('SecPal/.github')
            ->and($checkouts[0]['with']['ref'])->toMatch('/\\A[0-9a-f]{40}\\z/')
            ->and($checkouts[0]['with']['persist-credentials'])->toBeFalse()
            ->and(containerPublishingRunScripts($job))->toContain('requirements/vulnerability-policy.txt');
        $references[] = $checkouts[0]['with']['ref'];
    }

    expect(array_unique($references))->toHaveCount(1);
    foreach ([$publisher, $native] as $workflow) {
        foreach ($workflow['jobs'] as $job) {
            foreach ($job['steps'] ?? [] as $step) {
                if (($step['with']['path'] ?? null) === '.context/publisher-governance') {
                    expect($step['with']['ref'])->toBe($references[0]);
                }
            }
        }
    }
    $accept = $publisher['jobs']['accept'];
    expect(containerPublishingRunScripts($accept))->toContain('candidate-context')
        ->not->toContain('decision-revision', '.context/admission-decision');

    foreach ($publisher['jobs'] as $job) {
        if (isset($job['steps'])) {
            expect(containerPublishingRunScripts($job))->not->toContain('check-security-improvement', 'admit-api-security-patch');
        }
    }
    expect((string) file_get_contents($root.'/scripts/publish-container.sh'))->not->toContain('scan-v2.schema.json')
        ->and((string) file_get_contents($root.'/scripts/container-publisher.py'))->toContain('secpal-trivy-repository-scan-v5.schema.json');
});

it('keeps the required Pest context blocking for every unsuccessful native result', function (): void {
    $root = dirname(__DIR__, 2);
    $ci = Yaml::parseFile($root.'/.github/workflows/php-ci.yml');
    expect($ci['jobs']['native']['uses'] ?? null)->toBe('./.github/workflows/container-image.yml')
        ->and($ci['jobs']['native']['if'] ?? null)->toBe("github.event_name == 'pull_request'")
        ->and($ci['on']['pull_request'])->toBe(['branches' => ['main']])
        ->and($ci['jobs']['test'])->not->toHaveKeys(['needs', 'if'])
        ->and($ci['jobs']['acceptance']['name'] ?? null)->toBe('PEST Tests')
        ->and($ci['jobs']['acceptance']['needs'] ?? null)->toBe(['native', 'test'])
        ->and($ci['jobs']['acceptance']['if'] ?? null)->toBe('${{ always() }}');

    $gate = $ci['jobs']['acceptance']['steps'][0];
    expect($gate['env']['NATIVE_RESULT'] ?? null)->toBe('${{ needs.native.result }}')
        ->and($gate['env']['TEST_RESULT'] ?? null)->toBe('${{ needs.test.result }}');

    $results = ['success', 'failure', 'cancelled', 'skipped', 'neutral', 'timed_out', ''];
    foreach (['pull_request', 'push'] as $event) {
        foreach ($results as $native) {
            foreach ($results as $tests) {
                $process = new Symfony\Component\Process\Process(
                    ['bash', '-e', '-c', $gate['run']],
                    env: ['GITHUB_EVENT_NAME' => $event, 'NATIVE_RESULT' => $native, 'TEST_RESULT' => $tests],
                );
                $process->run();
                expect($process->isSuccessful())->toBe($tests === 'success' && ($event === 'push' || $native === 'success'));
            }
        }
    }
});

it('shares database-free native Buildah builds without PR publication or emulation', function (): void {
    $root = dirname(__DIR__, 2);
    $ci = Yaml::parseFile($root.'/.github/workflows/container-image.yml');
    $build = (string) file_get_contents($root.'/scripts/build-container.sh');
    expect($ci['permissions'])->toBe(['contents' => 'read', 'actions' => 'read'])
        ->and(array_keys($ci['on']))->toBe(['workflow_call'])
        ->and($ci['jobs']['build-and-test']['needs'])->toBe(['applicability', 'validate'])
        ->and($ci['jobs']['build-and-test']['steps'][0]['with']['path'])->toBe('source')
        ->and($ci['jobs']['build-and-test']['defaults']['run']['working-directory'])->toBe('source')
        ->and(containerPublishingRunScripts($ci['jobs']['build-and-test']))->toContain('"$RUNNER_TEMP/secpal-native/$NATIVE_ARCH"')
        ->and($ci['jobs']['build-and-test']['strategy']['matrix']['include'])->toBe([
            ['arch' => 'amd64', 'runner' => 'ubuntu-24.04'],
            ['arch' => 'arm64', 'runner' => 'ubuntu-24.04-arm'],
        ])
        ->and(containerPublishingRunScripts($ci['jobs']['validate']))
        ->toContain('composer test:container-policy', 'python3 tests/container-publisher.py',
            'hadolint/hadolint:v2.14.0-debian@sha256:', 'koalaman/shellcheck:v0.10.0@sha256:')
        ->and($ci['jobs']['validate'])->not->toHaveKeys(['services', 'env'])
        ->and($build)->toContain('buildah build --format oci', '--timestamp "$epoch"', '--pull=never',
            '--file "$snapshot/$containerfile"', 'runtime-definition --runtime "$runtime"', 'prepare-snapshot', '--http-proxy=false',
            'Foreign-architecture emulation is not native evidence', 'EXPECTED_ARCH="$arch"');
    foreach (['container-image.yml', 'publish-container.yml'] as $file) {
        $w = Yaml::parseFile($root.'/.github/workflows/'.$file);
        foreach (containerPublishingActionNames($w) as $action) {
            expect($action)->not->toStartWith('docker/');
        }
        expect((string) file_get_contents($root.'/.github/workflows/'.$file))
            ->not->toContain('buildx', 'buildkit', 'setup-qemu', 'binfmt');
    }
    expect($build)->not->toMatch('/\bdocker\s|\bpodman\s+build\b/');
});

it('requires read-only local pair evidence before starting the registry writer', function (): void {
    $root = dirname(__DIR__, 2);
    $ci = Yaml::parseFile($root.'/.github/workflows/container-image.yml');
    $publisher = containerPublishingWorkflow();
    $qualification = $ci['jobs']['qualify-pair'];
    $prepare = $publisher['jobs']['prepare'];
    $artifact = '${{ needs.build.outputs.pre-registry-evidence-id }}';

    expect($qualification['permissions'])->toBe(['contents' => 'read', 'actions' => 'read'])
        ->and($ci['on']['workflow_call']['outputs']['pre-registry-evidence-id']['value'])
        ->toBe('${{ jobs.qualify-pair.outputs.pre-registry-evidence-id }}')
        ->and($qualification['outputs']['pre-registry-evidence-id'])
        ->toContain("github.event_name != 'pull_request'", "steps.qualification.outcome == 'success'", 'steps.evidence.outputs.artifact-id')
        ->and(containerPublishingRunScripts($qualification))->toContain('qualify-unpublished-pair')
        ->and($prepare['needs'])->toContain('build', 'repository-security')
        ->and(array_column(array_column($prepare['steps'], 'with'), 'artifact-ids'))->toContain($artifact);
});

it('binds remote manifest config and native runtime content before acceptance', function (): void {
    $root = dirname(__DIR__, 2);
    $script = (string) file_get_contents($root.'/scripts/publish-container.sh');
    expect($script)->toContain('= SecPal/api', '= workflow_dispatch', '= refs/heads/main',
        'container-publisher.py prepare', 'cmp "$prepared/index.json" "$prepared/remote-index.json"',
        'cmp "$prepared/platform-$arch.json" "$prepared/remote-platform-$arch.json"',
        'cmp "$prepared/config-$arch.json" "$prepared/remote-config-$arch.json"',
        'podman pull --authfile "$REGISTRY_AUTH_FILE" "$repository@$manifest"',
        'EXPECTED_ARCH="$arch" tests/docker/smoke.sh');
    expect((string) file_get_contents($root.'/tests/docker/smoke.sh'))->toContain(
        'EXPECTED_ARCH', 'unpack("v", substr($header, 18, 2))',
        'tests/docker/runtime-component.sh php-fpm', 'tests/docker/runtime-component.sh nginx',
        "POSTGRES_INITDB_ARGS='--auth-host=scram-sha-256'",
        'assert_http /health/live 200', 'assert_http /health/ready 200', 'podman stop --time 10',
    )->not->toContain('docker run', 'docker build', 'valkey_image=');
    expect((string) file_get_contents($root.'/tests/docker/runtime-component.sh'))
        ->toContain('apk info --installed libxml2=2.13.9-r5');
    expect((string) file_get_contents($root.'/docker/php-fpm/Containerfile'))
        ->toContain('libxml2=2.13.9-r5');
    expect(secPalApiImageReferenceIsCanonical('ghcr.io/secpal/api@sha256:'.str_repeat('a', 64)))->toBeTrue()
        ->and(secPalApiImageReferenceIsCanonical('ghcr.io/secpal/api:build-example-42-1'))->toBeFalse();
});

it('keeps Syft authoritative and scans immutable artifacts independently', function (): void {
    $root = dirname(__DIR__, 2);
    expect((string) file_get_contents($root.'/scripts/build-container.sh'))
        ->toContain('"$tools/syft" scan', '"oci-dir:$output/image"', 'spdx-json=', 'verify-syft');
    expect((string) file_get_contents($root.'/scripts/scan-container-artifact.sh'))->toContain(
        'test "$GITHUB_REF" = refs/heads/security/deployment-93-openssl-composer-native',
        'python3 -I .context/ci-scope/native-ci.py verify --proof .context/ci-scope/scope.json',
        'secpal-vulnerability-reevaluation.py" scan-grype',
        '--archive "$tools/grype.tar.gz"', '--spdx "$output/sbom/syft.spdx.json"',
        '--association "$output/sbom/association.json"', '--provenance "$output/grype-input.json"',
        '--metadata "$output/grype-metadata.json"',
        '"$tools/trivy" --config "$cache/config.yaml" image', '"$registry@$manifest"', '--platform "linux/$arch"',
        'secpal-vulnerability-reevaluation.py', 'secpal-vulnerability-policy.py',
        'policies/vulnerability-triage-v1.json', "policy['evidence_health']['state']!='HEALTHY'",
    )->not->toContain('--ignore-unfixed', '--severity ', '--exit-code 0');
    $tools = (string) file_get_contents($root.'/scripts/container-tools.sh');
    expect($tools)->toContain('sha256sum --check --strict');
    foreach (['syft', 'grype', 'trivy', 'oras'] as $tool) {
        $checksum = '(?:[0-9a-f]{64}|"[0-9a-f]{64}"|"\$(?:[A-Za-z_][A-Za-z0-9_]*|\{[A-Za-z_][A-Za-z0-9_]*\})")';
        $pattern = '/^\h*download '.preg_quote($tool, '/').' "?https:\/\/[^\s"]+\/'.preg_quote($tool, '/').'_[0-9]+\.[0-9]+\.[0-9]+_[Ll]inux[_-][^\s"]+\.tar\.gz"?\h+'.$checksum.'\h*(?:#[^\r\n]*)?$/m';
        expect($tools)->toMatch($pattern);
        $archive = 'download '.$tool.' https://secpal.dev/fixtures/'.$tool.'_9.8.7_linux_amd64.tar.gz';
        expect($archive)->not->toMatch($pattern);
        expect($archive.' '.str_repeat('a', 64))->toMatch($pattern);
    }
});

it('attests index platforms SBOMs and build evidence through exact GitHub identities', function (): void {
    $root = dirname(__DIR__, 2);
    $w = containerPublishingWorkflow();
    $subjects = [];
    foreach ($w['jobs']['attest']['steps'] as $step) {
        if (str_starts_with($step['uses'] ?? '', 'actions/attest@')) {
            $subjects[] = $step['with']['subject-digest'];
            expect($step['with']['push-to-registry'])->toBeTrue()
                ->and($step['with']['create-storage-record'])->toBeFalse();
        }
    }
    expect($w['jobs']['attest']['name'])->toContain("format('Attest candidate index platforms and Syft artifacts ({0})', matrix.component)");
    expect($subjects)->toHaveCount(5);
    foreach (['index_digest', 'amd64_digest', 'arm64_digest', 'amd64_sbom_digest', 'arm64_sbom_digest'] as $key) {
        expect(implode("\n", $subjects))->toContain('fromJSON(needs.prepare.outputs.candidates)[matrix.component].'.$key);
    }
    foreach (['publish-container.sh', 'scan-container-artifact.sh'] as $name) {
        expect((string) file_get_contents($root.'/scripts/'.$name))->toContain(
            '--bundle-from-oci', '--repo SecPal/api',
            '--signer-workflow SecPal/api/.github/workflows/publish-container.yml',
            '--signer-digest "$GITHUB_SHA"', '--source-ref refs/heads/main',
            '--source-digest "$GITHUB_SHA"', '--deny-self-hosted-runners');
    }
    expect(containerPublishingRunScripts($w['jobs']['accept']))->toContain(
        'publish-container.sh evidence', 'gh attestation verify',
        'publish-container.sh retain-evidence', 'publish-container.sh accept');
});

it('writes one discovery pointer only after verified acceptance and retains tags', function (): void {
    $root = dirname(__DIR__, 2);
    $script = (string) file_get_contents($root.'/scripts/publish-container.sh');
    $accept = substr($script, strpos($script, "\n    accept)"));
    expect(substr_count($script, '"$tools/oras" tag '))->toBe(1)
        ->and($accept)->toContain('published_tag="runtime-pair-$GITHUB_SHA-$GITHUB_RUN_ID-$candidate_attempt"',
            'verify_attestation "$evidence_digest"', 'verify_component_evidence "$role" "$readback"',
            'cmp "$prepared/runtime-pair.json" "$readback/runtime-pair.json"',
            'publish_discovery "$evidence_digest" "$published_tag" "$prepared/build-evidence-manifest.json"')
        ->and(strpos($accept, 'verify_attestation "$evidence_digest"'))->toBeLessThan(strpos($accept, 'publish_discovery "$evidence_digest"'))
        ->and($script)->toContain('cmp "$source_manifest" "$prepared/existing-discovery.json"',
            'cmp "$source_manifest" "$prepared/discovery-index.json"')
        ->and($script)->not->toContain(':latest', ':main', 'crane copy');
    expect((string) file_get_contents($root.'/docs/containers.md'))->toContain(
        '## Run-tag retention', 'GHCR does not provide a proven tag-only deletion operation',
        'No publisher job or scheduled workflow has cleanup authority',
        'Distinct publication runs do not share discovery tags');
});

it('pins actions and disables persisted checkout credentials', function (): void {
    $root = dirname(__DIR__, 2);
    foreach (['container-image.yml', 'publish-container.yml'] as $file) {
        $w = Yaml::parseFile($root.'/.github/workflows/'.$file);
        foreach ($w['jobs'] as $job) {
            foreach ($job['steps'] ?? [] as $step) {
                if (! isset($step['uses'])) {
                    continue;
                }
                expect($step['uses'])->toMatch('/\A[^@\s]+@[0-9a-f]{40}\z/');
                if (str_starts_with($step['uses'], 'actions/checkout@')) {
                    expect($step['with']['persist-credentials'])->toBeFalse();
                }
            }
        }
    }
});

it('forbids registry deletion across workflows and repository scripts', function (): void {
    foreach (containerPublishingAutomationFiles() as $file) {
        expect(containerPublishingContainsForbiddenDeletion((string) file_get_contents($file)), $file)->toBeFalse();
    }
});

it('recognizes prohibited registry writes and every Docker prune family', function (string $command): void {
    expect($command)->toMatch(containerPublishingForbiddenCommandPattern());
})->with([
    'docker push ghcr.io/secpal/api:test',
    'docker manifest push ghcr.io/secpal/api:test',
    'docker buildx build --push --tag registry.example/secpal/api:test .',
    'docker buildx build --output type=registry,name=registry.example/secpal/api:test .',
    'docker buildx build -o type=registry,name=registry.example/secpal/api:test .',
    'docker buildx bake release --push',
    'docker buildx imagetools create --tag registry.example/secpal/api:test source',
    'oras push registry.example/secpal/api:test image.tar',
    'oras copy ghcr.io/secpal/api:test registry.example/secpal/api:test',
    'crane push image.tar registry.example/secpal/api:test',
    'crane copy source destination',
    'skopeo copy source destination',
    'regctl manifest put registry.example/secpal/api:test',
    'regctl image copy source destination',
    'podman push registry.example/secpal/api:test',
    'curl --request PUT https://registry.example/v2/api/manifests/test',
    'curl -X POST https://registry.example/v2/api/blobs/uploads/',
    'curl --request PATCH https://registry.example/v2/api/blobs/uploads/id',
    'curl -X DELETE https://registry.example/v2/api/manifests/test',
    'docker container prune --force',
    'docker image prune --force',
    'docker network prune --force',
    'docker system prune --force',
    'docker volume prune --force',
    'docker builder prune --force',
    'docker buildx prune --force',
]);

it('recognizes prohibited registry deletion commands', function (string $command): void {
    expect(containerPublishingContainsForbiddenDeletion($command))->toBeTrue();
})->with([
    'gh api --method DELETE /orgs/SecPal/packages/container/api/versions/123',
    'gh api --method=DELETE /orgs/SecPal/packages/container/api/versions/123',
    'gh api -X DELETE /orgs/SecPal/packages/container/api/versions/123',
    'gh api -XDELETE /orgs/SecPal/packages/container/api/versions/123',
    "gh api \\\n  --method DELETE /orgs/SecPal/packages/container/api/versions/123",
    "gh api --method \\\n  DELETE /orgs/SecPal/packages/container/api/versions/123",
    "gh api \\\n  graphql -f query='mutation { deletePackageVersion(input: {}) { success } }'",
    "gh api graphql -f query='mutation { deletePackageVersion(input: {}) { success } }'",
    "gh api graphql -f query='mutation { remove: deletePackageVersion(input: {}) { success } }'",
    'oras manifest delete ghcr.io/secpal/api:build-deadbeef-1-1',
    'crane delete ghcr.io/secpal/api:build-deadbeef-1-1',
    'skopeo delete docker://ghcr.io/secpal/api:build-deadbeef-1-1',
    'regctl manifest delete ghcr.io/secpal/api:build-deadbeef-1-1',
    'regctl image rm ghcr.io/secpal/api:build-deadbeef-1-1',
    'regctl tag rm ghcr.io/secpal/api:build-deadbeef-1-1',
    'docker buildx imagetools rm ghcr.io/secpal/api:build-deadbeef-1-1',
]);

it('recognizes a prohibited folded YAML registry deletion command', function (): void {
    $workflow = Yaml::parse(<<<'YAML'
        steps:
          - run: >-
              gh api
              --method DELETE
              /orgs/SecPal/packages/container/api/versions/123
        YAML);

    expect($workflow['steps'][0]['run'])
        ->not->toBeNull();
    expect(containerPublishingContainsForbiddenDeletion($workflow['steps'][0]['run']))
        ->toBeTrue();
});

it('bounds GraphQL deletion detection to the gh api command', function (): void {
    $commands = <<<'SHELL'
        gh api graphql -f query='query { viewer { login } }'
        printf '%s\n' 'deletePackageVersion is forbidden by policy'
        SHELL;

    expect(containerPublishingContainsForbiddenDeletion($commands))->toBeFalse();
});

it('ignores a prohibited GraphQL field named only in an inline shell comment', function (): void {
    $command = "gh api graphql -f query='query { viewer { login } }' "
        .'# deletePackageVersion is forbidden by policy';

    expect(containerPublishingContainsForbiddenDeletion($command))->toBeFalse();
});

it('ignores a prohibited GraphQL field named only in a folded shell comment', function (): void {
    $workflow = Yaml::parse(<<<'YAML'
        steps:
          - run: >-
              gh api graphql -f query='query { viewer { login } }'
              # deletePackageVersion is forbidden by policy
        YAML);

    expect(containerPublishingContainsForbiddenDeletion($workflow['steps'][0]['run']))
        ->toBeFalse();
});

it('preserves hash characters inside a quoted destructive GraphQL query', function (): void {
    $command = <<<'SHELL'
        gh api graphql -f query='mutation { audit(value: "#") deletePackageVersion(input: {}) { success } }'
        SHELL;

    expect(containerPublishingContainsForbiddenDeletion($command))->toBeTrue();
});

it('limits the pinned credential handoff to OCI attestation windows and always restores it', function (): void {
    $workflow = containerPublishingParsedWorkflowFile(containerPublishingWorkflowPath());
    $handoffJobs = [];

    foreach ($workflow['jobs'] as $name => $job) {
        $steps = $job['steps'] ?? [];
        $installs = array_keys(array_filter($steps, fn (array $step): bool => str_contains(
            $step['run'] ?? '', 'python3 scripts/container-attestation-auth.py install',
        )));
        if ($installs === []) {
            continue;
        }

        $handoffJobs[] = $name;
        expect($installs)->toHaveCount(1);
        $oci = array_keys(array_filter($steps, fn (array $step): bool => ($step['with']['push-to-registry'] ?? false) === true));
        $cleanup = array_keys(array_filter($steps, fn (array $step): bool => str_contains(
            $step['run'] ?? '', 'python3 scripts/container-attestation-auth.py cleanup',
        )));
        expect($cleanup)->toHaveCount(1);
        expect($installs[0])->toBeLessThan(min($oci));
        expect($cleanup[0])->toBeGreaterThan(max($oci));
        expect($steps[$cleanup[0]]['if'])->toBe('always()');
        $expected = ['contents' => 'read'];
        if (isset($job['permissions']['actions'])) {
            $expected['actions'] = 'read';
        }
        $expected += ['packages' => 'write', 'attestations' => 'write', 'id-token' => 'write'];
        expect($job['permissions'])->toBe($expected);

        if ($name === 'accept') {
            $document = array_find_key($steps, fn (array $step): bool => ($step['id'] ?? '') === 'document');
            $publish = array_find_key($steps, fn (array $step): bool => str_contains(
                $step['run'] ?? '', 'scripts/publish-container.sh accept',
            ));
            expect($document)->toBeLessThan($installs[0]);
            expect($cleanup[0])->toBeLessThan($publish);
        }
    }

    expect($handoffJobs)->toBe(['attest', 'accept']);
});

it('attests only the two supported runtime components and their complete pair', function (): void {
    $w = containerPublishingWorkflow();

    expect($w['jobs']['attest']['strategy']['matrix']['component'])->toBe(['php-fpm', 'nginx'])
        ->and($w['jobs']['build'])->not->toHaveKey('with');
    $steps = $w['jobs']['accept']['steps'];
    $document = array_find($steps, fn (array $step): bool => ($step['id'] ?? null) === 'document');
    expect(explode("\n", trim($document['with']['subject-path'])))->toBe([
        '.context/publisher/runtime-pair.json',
        '.context/publisher/php-fpm/build-evidence.json',
        '.context/publisher/nginx/build-evidence.json',
    ]);
});

it('limits OCI dependency updates to the supported runtime definitions', function (): void {
    $root = dirname(__DIR__, 2);
    $updaters = Yaml::parseFile($root.'/.github/dependabot.yml')['updates'];
    $oci = array_find($updaters, fn (array $updater): bool => $updater['package-ecosystem'] === 'docker');
    expect($oci['directories'])->toBe(['/docker/php-fpm', '/docker/nginx'])
        ->and($oci['ignore'])->toBe([
            ['dependency-name' => 'library/php', 'update-types' => ['version-update:semver-minor', 'version-update:semver-major']],
            ['dependency-name' => 'library/nginx', 'update-types' => ['version-update:semver-minor', 'version-update:semver-major']],
        ]);

    $caller = Yaml::parseFile($root.'/.github/workflows/dependabot-auto-merge.yml');
    $rules = json_decode($caller['jobs']['auto-merge']['with']['docker-rules'], true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($rules, 'paths', 'image'))->toBe([
        'library/composer' => ['docker/php-fpm/Containerfile'],
        'library/php' => ['docker/php-fpm/Containerfile'],
        'library/nginx' => ['docker/nginx/Containerfile'],
    ])->and(array_column($rules, 'line', 'image'))->toBe([
        'library/composer' => '2',
        'library/php' => '8.4',
        'library/nginx' => '1.30',
    ])->and(array_column($rules, 'enforceLine', 'image'))->toBe([
        'library/php' => true,
        'library/nginx' => true,
    ]);
});
