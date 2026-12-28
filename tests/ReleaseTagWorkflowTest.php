<?php

declare(strict_types=1);

namespace voku\AgentGraph\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Runs the real tag script from .github/workflows/release-tag.yml against a real Git
 * repository whose `origin` is a local bare repository, so tagging and pushing happen
 * for real and nothing is faked.
 */
final class ReleaseTagWorkflowTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        foreach (['git', 'jq', 'bash'] as $binary) {
            if (trim((string) shell_exec('command -v ' . escapeshellarg($binary))) === '') {
                self::markTestSkipped($binary . ' is required to run the release workflow script.');
            }
        }
        $this->root = sys_get_temp_dir() . '/agent-graph-release-tag-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->root . '/origin.git', 0777, true));
        self::assertTrue(mkdir($this->root . '/work'));
        $this->git($this->root . '/origin.git', 'init', '--bare', '--quiet');
        $this->git($this->root . '/work', 'init', '--quiet', '-b', 'main');
        $this->git($this->root . '/work', 'remote', 'add', 'origin', $this->root . '/origin.git');
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    /**
     * The newest section sits at the top of a CHANGELOG larger than the pipe buffer. A
     * `git show | grep -q` check under pipefail sees grep exit early, git die with SIGPIPE
     * and the whole pipeline fail, so a present section was reported missing.
     */
    public function testTagsATargetWhoseLargeChangelogStartsWithTheReleaseSection(): void
    {
        $changelog = "# Changelog\n\n## 1.2.3\n\n- Release entry.\n\n"
            . str_repeat("- Historical entry that keeps the file larger than a pipe buffer.\n", 4000);
        self::assertGreaterThan(65536 * 3, strlen($changelog));
        $target = $this->commitRelease('1.2.3', $changelog);

        $result = $this->runReleaseScript();

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame($target, $this->git($this->root . '/origin.git', 'rev-list', '-n', '1', '1.2.3'));
        self::assertSame('tag', $this->git($this->root . '/origin.git', 'cat-file', '-t', '1.2.3'));
    }

    public function testRefusesAChangelogHeadingThatOnlyMatchesTheVersionAsARegex(): void
    {
        $changelog = "# Changelog\n\n## 1x2x3\n\n- Release entry.\n";
        $this->commitRelease('1.2.3', $changelog);

        $result = $this->runReleaseScript();

        self::assertNotSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString("CHANGELOG.md has no '## 1.2.3' section", $result['output']);
        self::assertSame('', $this->git($this->root . '/origin.git', 'tag', '--list', '1.2.3'));
    }

    public function testTagsFromTheCurrentMainSnapshotWhenTheEventCheckoutIsOlder(): void
    {
        $changelog = "# Changelog\n\n## 1.2.3\n\n- Release entry.\n";
        $target = $this->commitRelease('1.2.3', $changelog);
        $eventCheckout = $this->git($this->root . '/work', 'rev-parse', 'HEAD');
        $this->git($this->root . '/work', '-c', 'user.name=test', '-c', 'user.email=test@example.invalid', 'commit', '--quiet', '--allow-empty', '-m', 'empty follow-up');
        $this->publishMain();
        $this->git($this->root . '/work', 'checkout', '--quiet', '--detach', $eventCheckout);

        $result = $this->runReleaseScript();

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame($target, $this->git($this->root . '/origin.git', 'rev-list', '-n', '1', '1.2.3'));
        self::assertSame('tag', $this->git($this->root . '/origin.git', 'cat-file', '-t', '1.2.3'));
    }

    public function testRefusesATargetWithoutTheReleaseSection(): void
    {
        $changelog = "# Changelog\n\n## 1.2.2\n\n"
            . str_repeat("- Historical entry that keeps the file larger than a pipe buffer.\n", 4000);
        // The outside-markers check requires the target to match main except for .release files,
        // so a missing section at the target is also missing on main.
        $this->commitRelease('1.2.3', $changelog);

        $result = $this->runReleaseScript();

        self::assertNotSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString("CHANGELOG.md has no '## 1.2.3' section", $result['output']);
        self::assertSame('', $this->git($this->root . '/origin.git', 'tag', '--list', '1.2.3'));
    }

    public function testAcceptsAnExistingAnnotatedTagAtTheMarkerTarget(): void
    {
        $changelog = "# Changelog\n\n## 1.2.3\n\n- Release entry.\n";
        $target = $this->commitRelease('1.2.3', $changelog);
        $this->git($this->root . '/work', '-c', 'user.name=test', '-c', 'user.email=test@example.invalid', 'tag', '-a', '1.2.3', $target, '-m', 'agent-graph 1.2.3');
        $this->git($this->root . '/work', 'push', '--quiet', 'origin', 'refs/tags/1.2.3');

        $result = $this->runReleaseScript();

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('already exists at the expected target', $result['output']);
        self::assertSame($target, $this->git($this->root . '/origin.git', 'rev-list', '-n', '1', '1.2.3'));
    }

    public function testRefusesToMoveAnExistingTag(): void
    {
        $changelog = "# Changelog\n\n## 1.2.3\n\n- Release entry.\n";
        $this->commitRelease('1.2.3', $changelog);
        $moved = $this->git($this->root . '/work', 'rev-parse', 'HEAD');
        $this->git($this->root . '/work', '-c', 'user.name=test', '-c', 'user.email=test@example.invalid', 'tag', '-a', '1.2.3', $moved, '-m', 'moved');
        $this->git($this->root . '/work', 'push', '--quiet', 'origin', 'refs/tags/1.2.3');

        $result = $this->runReleaseScript();

        self::assertNotSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('refusing to move or recreate it', $result['output']);
        self::assertSame($moved, $this->git($this->root . '/origin.git', 'rev-list', '-n', '1', '1.2.3'));
    }

    public function testRefusesALightweightExistingTag(): void
    {
        $changelog = "# Changelog\n\n## 1.2.3\n\n- Release entry.\n";
        $target = $this->commitRelease('1.2.3', $changelog);
        $this->git($this->root . '/work', 'tag', '1.2.3', $target);
        $this->git($this->root . '/work', 'push', '--quiet', 'origin', 'refs/tags/1.2.3');

        $result = $this->runReleaseScript();

        self::assertNotSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('not an annotated tag', $result['output']);
        self::assertSame('commit', $this->git($this->root . '/origin.git', 'cat-file', '-t', '1.2.3'));
    }

    public function testRefusesATargetThatIsNotAnAncestorOfOriginMain(): void
    {
        $changelog = "# Changelog\n\n## 1.2.3\n\n- Release entry.\n";
        $this->commitRelease('1.2.3', $changelog);
        $this->git($this->root . '/work', 'checkout', '--quiet', '--orphan', 'other');
        file_put_contents($this->root . '/work/CHANGELOG.md', $changelog);
        $this->git($this->root . '/work', 'add', 'CHANGELOG.md');
        $this->git($this->root . '/work', '-c', 'user.name=test', '-c', 'user.email=test@example.invalid', 'commit', '--quiet', '-m', 'unrelated');
        $unrelated = $this->git($this->root . '/work', 'rev-parse', 'HEAD');
        $this->git($this->root . '/work', 'checkout', '--quiet', 'main');
        file_put_contents(
            $this->root . '/work/.release/1.2.3.json',
            json_encode(['version' => '1.2.3', 'target_sha' => $unrelated], JSON_THROW_ON_ERROR) . "\n",
        );
        $this->git($this->root . '/work', 'add', '.release/1.2.3.json');
        $this->git($this->root . '/work', '-c', 'user.name=test', '-c', 'user.email=test@example.invalid', 'commit', '--quiet', '-m', 'bad marker');
        $this->publishMain();

        $result = $this->runReleaseScript();

        self::assertNotSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('not an ancestor of origin/main', $result['output']);
        self::assertSame('', $this->git($this->root . '/origin.git', 'tag', '--list', '1.2.3'));
    }

    public function testRefusesANonMainGitHubRef(): void
    {
        $changelog = "# Changelog\n\n## 1.2.3\n\n- Release entry.\n";
        $this->commitRelease('1.2.3', $changelog);

        $result = $this->runReleaseScript('refs/heads/feature');

        self::assertNotSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('Release tagging only runs from main', $result['output']);
        self::assertSame('', $this->git($this->root . '/origin.git', 'tag', '--list', '1.2.3'));
    }

    /**
     * Commit the release target, then a later commit carrying the marker, like the
     * repository's two-step release flow. Returns the target SHA.
     */
    private function commitRelease(string $version, string $targetChangelog): string
    {
        $work = $this->root . '/work';
        file_put_contents($work . '/CHANGELOG.md', $targetChangelog);
        $this->git($work, 'add', 'CHANGELOG.md');
        $this->git($work, '-c', 'user.name=test', '-c', 'user.email=test@example.invalid', 'commit', '--quiet', '-m', 'release notes');
        $target = $this->git($work, 'rev-parse', 'HEAD');

        mkdir($work . '/.release');
        file_put_contents($work . '/.release/' . $version . '.json', json_encode(['version' => $version, 'target_sha' => $target], JSON_THROW_ON_ERROR) . "\n");
        $this->git($work, 'add', '.');
        $this->git($work, '-c', 'user.name=test', '-c', 'user.email=test@example.invalid', 'commit', '--quiet', '-m', 'release marker');
        $this->publishMain();

        return $target;
    }

    private function publishMain(): void
    {
        $this->git($this->root . '/work', 'push', '--quiet', 'origin', 'HEAD:main');
    }

    /** @return array{exit: int, output: string} */
    private function runReleaseScript(?string $githubRef = null): array
    {
        $workflow = file_get_contents(__DIR__ . '/../.github/workflows/release-tag.yml');
        self::assertIsString($workflow);
        self::assertSame(1, preg_match('~^        run: \|\R(?<script>(?:^ {10}.*\R|^\R)*)~m', $workflow, $matches));
        if (!isset($matches['script'])) {
            self::fail('Release workflow has no executable tag script.');
        }
        $script = preg_replace('~^ {10}~m', '', $matches['script']);
        self::assertIsString($script);
        file_put_contents($this->root . '/release-tag.sh', $script);

        // CI sets GITHUB_REF to the pull-request branch. The extracted script must not
        // inherit that, or every case fails the main-only guard before the release checks.
        $environment = 'env -u GITHUB_REF';
        if ($githubRef !== null) {
            $environment .= ' GITHUB_REF=' . escapeshellarg($githubRef);
        }

        $output = [];
        $exit = 0;
        exec(
            'cd ' . escapeshellarg($this->root . '/work') . ' && ' . $environment . ' bash ' . escapeshellarg($this->root . '/release-tag.sh') . ' 2>&1',
            $output,
            $exit,
        );

        return ['exit' => $exit, 'output' => implode("\n", $output)];
    }

    private function git(string $directory, string ...$arguments): string
    {
        $output = [];
        $exit = 0;
        exec('git -C ' . escapeshellarg($directory) . ' ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return trim(implode("\n", $output));
    }
}
