<?php

/**
 * This file is part of the package magicsunday/webtrees-fan-chart.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\FanChart\Test\Release;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_diff;
use function array_filter;
use function array_slice;
use function array_values;
use function chmod;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function is_dir;
use function is_file;
use function mkdir;
use function preg_quote;
use function scandir;
use function shell_exec;
use function str_starts_with;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;

/**
 * Tests the release-publish target of Make/release.mk against stubbed git and gh commands. The cases that check what
 * the push steps send to a remote run the real git against a bare remote instead.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-fan-chart/
 */
#[CoversNothing]
final class ReleasePublishTest extends TestCase
{
    /**
     * Runs the commands of the scratch copy.
     */
    private ProcessRunner $processRunner;

    /**
     * The package name of the module, read from its parameter file.
     */
    private string $moduleName = '';

    private string $workDir = '';

    protected function setUp(): void
    {
        $this->processRunner = new ProcessRunner();
        $this->moduleName    = ModuleParameters::moduleName();

        $base = tempnam(sys_get_temp_dir(), 'release-publish-');
        self::assertIsString($base);

        unlink($base);

        $this->workDir = $base;

        mkdir($this->workDir . '/bin', 0o777, true);
        mkdir($this->workDir . '/tmp', 0o777, true);
        mkdir($this->workDir . '/module', 0o777, true);

        $root = dirname(__DIR__, 2);

        $this->processRunner->execute(['cp', '-R', $root . '/Makefile', $root . '/Make', $this->workDir . '/module/'], $this->workDir);

        file_put_contents($this->workDir . '/module/' . $this->moduleName . '.zip', 'archive');

        $this->installPushRecordingGit('main');
        $this->installArchiveCommit('c0ffee');
    }

    protected function tearDown(): void
    {
        $this->processRunner->execute(['rm', '-rf', $this->workDir], sys_get_temp_dir());
    }

    /**
     * A failed gh release create must fail the target, keep the archive and still remove the notes file.
     */
    #[Test]
    public function failsWhenTheReleaseCannotBeCreated(): void
    {
        $this->installStub(
            'gh',
            "#!/bin/sh\n"
            . "if [ \"\$1\" = release ]; then echo 'gh: release failed' >&2; exit 3; fi\n"
            . "echo stub\n"
        );

        [$status, $output] = $this->publish();

        self::assertNotSame(0, $status);
        self::assertStringNotContainsString('RELEASE_PUBLISHED', $output);
        self::assertFileExists($this->workDir . '/module/' . $this->moduleName . '.zip');
        self::assertSame([], $this->leftoverTemporaryFiles());
    }

    /**
     * A failed generation of the release notes must fail the target before a release is created.
     */
    #[Test]
    public function failsWhenTheReleaseNotesCannotBeGenerated(): void
    {
        $this->installStub(
            'gh',
            "#!/bin/sh\n"
            . "if [ \"\$1\" = release ]; then touch \"$this->workDir/release-created\"; exit 0; fi\n"
            . "echo 'gh: notes failed' >&2; exit 4\n"
        );

        [$status, $output] = $this->publish();

        self::assertNotSame(0, $status);
        self::assertStringNotContainsString('RELEASE_PUBLISHED', $output);
        self::assertFalse(is_file($this->workDir . '/release-created'));
        self::assertFileExists($this->workDir . '/module/' . $this->moduleName . '.zip');
        self::assertSame([], $this->leftoverTemporaryFiles());
    }

    /**
     * A tag without a release is the normal case. The stub answers the lookup with a failure, which counts as no
     * release, so the release is created and nothing is deleted.
     */
    #[Test]
    public function createsTheReleaseWhenTheTagHasNone(): void
    {
        $this->installReleaseStateStub('');

        [$status] = $this->publish();

        self::assertSame(0, $status);
        self::assertSame(['release view', 'release create'], $this->releaseCalls());
        $this->assertLookupAskedForTheDraftStateOfTheTag();
        $this->assertReleaseCreatedForTheTagWithTheArchive();
    }

    /**
     * An interrupted earlier attempt leaves a draft release without the asset. The rerun removes that draft before
     * it creates the release, and it keeps the tag, which the immutable-tags ruleset would not let go anyway.
     */
    #[Test]
    public function removesTheDraftOfAnEarlierAttemptBeforeCreatingTheRelease(): void
    {
        $this->installReleaseStateStub('true');

        [$status, $output] = $this->publish();

        self::assertSame(0, $status);
        self::assertStringContainsString('RELEASE_PUBLISHED version=9.9.9', $output);
        self::assertSame(['release view', 'release delete', 'release create'], $this->releaseCalls());
        self::assertStringContainsString("release delete 9.9.9 --yes\n", $this->ghCalls());
        self::assertStringNotContainsString('--cleanup-tag', $this->ghCalls());
        $this->assertLookupAskedForTheDraftStateOfTheTag();
        $this->assertReleaseCreatedForTheTagWithTheArchive();
    }

    /**
     * A draft that cannot be removed stops the target before a release is created. The archive stays for the next
     * attempt and no notes file is left behind.
     */
    #[Test]
    public function stopsWhenTheDraftOfAnEarlierAttemptCannotBeRemoved(): void
    {
        $this->installReleaseStateStub('true', 5);

        [$status, $output] = $this->publish();

        self::assertNotSame(0, $status);
        self::assertStringNotContainsString('RELEASE_PUBLISHED', $output);
        self::assertSame(['release view', 'release delete'], $this->releaseCalls());
        self::assertStringContainsString("release delete 9.9.9 --yes\n", $this->ghCalls());
        self::assertFileExists($this->workDir . '/module/' . $this->moduleName . '.zip');
        self::assertSame([], $this->leftoverTemporaryFiles());
    }

    /**
     * A release that is already published is never touched, so the rerun stops and keeps the archive.
     */
    #[Test]
    public function stopsWhenTheReleaseIsAlreadyPublished(): void
    {
        $this->installReleaseStateStub('false');

        [$status, $output] = $this->publish();

        self::assertNotSame(0, $status);
        self::assertStringContainsString('already published', $output);
        self::assertStringNotContainsString('RELEASE_PUBLISHED', $output);
        self::assertSame(['release view'], $this->releaseCalls());
        $this->assertLookupAskedForTheDraftStateOfTheTag();
        self::assertFileExists($this->workDir . '/module/' . $this->moduleName . '.zip');
        self::assertSame([], $this->leftoverTemporaryFiles());
    }

    /**
     * A working gh reports the publication and removes the archive. The tag is annotated, so the push is reached
     * only when the recipe resolves the tag to the commit that it points at, and the push names main and the tag.
     */
    #[Test]
    public function reportsThePublicationWhenTheReleaseIsCreated(): void
    {
        $this->installStub('gh', "#!/bin/sh\necho stub\n");

        [$status, $output] = $this->publish();

        self::assertSame(0, $status);
        self::assertStringContainsString('RELEASE_PUBLISHED version=9.9.9', $output);
        self::assertSame(
            "push --no-follow-tags origin main\npush --no-follow-tags origin refs/tags/9.9.9\n",
            file_get_contents($this->workDir . '/pushed')
        );
        self::assertFalse(is_file($this->workDir . '/module/' . $this->moduleName . '.zip'));
        self::assertSame([], $this->leftoverTemporaryFiles());
    }

    /**
     * Inline notes given as a variable on the command line arrive in the release without the shell reading them.
     */
    #[Test]
    public function passesInlineNotesOfTheCommandLineWithoutShellEvaluation(): void
    {
        $this->installRecordingStub();

        $notes = 'Fix `echo INJECTED` in the "chart" and the \'legend\'';

        [$status] = $this->publish(['NOTES=' . $notes]);

        self::assertSame(0, $status);
        self::assertStringEndsWith($notes . "\n", $this->recordedNotes());
    }

    /**
     * Inline notes given through the environment arrive in the release unchanged, dollar signs included.
     */
    #[Test]
    public function passesInlineNotesOfTheEnvironmentUnchanged(): void
    {
        $this->installRecordingStub();

        $notes = 'Cost $HOME-ish and $(id) and `echo INJECTED`';

        [$status] = $this->publish([], ['NOTES' => $notes]);

        self::assertSame(0, $status);
        self::assertStringEndsWith($notes . "\n", $this->recordedNotes());
    }

    /**
     * An inline note of the environment survives a sub-make that reaches the publish target, dollar signs included.
     */
    #[Test]
    public function passesInlineNotesOfTheEnvironmentThroughASubMake(): void
    {
        $this->installRecordingStub();

        file_put_contents(
            $this->workDir . '/module/sub-make.mk',
            "include Makefile\n\nvia-sub-make:\n\t@\$(MAKE) -f sub-make.mk release-publish VERSION=9.9.9\n"
        );

        $notes = 'Cost $HOME-ish and $(id) and `echo INJECTED`';

        [$status] = $this->processRunner->execute(
            ['make', '-f', 'sub-make.mk', 'via-sub-make'],
            $this->workDir . '/module',
            [
                'PATH'   => $this->workDir . '/bin:/usr/local/bin:/usr/bin:/bin',
                'TMPDIR' => $this->workDir . '/tmp',
                'HOME'   => $this->workDir,
                'NOTES'  => $notes,
            ]
        );

        self::assertSame(0, $status);
        self::assertStringEndsWith($notes . "\n", $this->recordedNotes());
    }

    /**
     * A raw note left in the environment of a top-level run is no release note, the notes are generated.
     */
    #[Test]
    public function ignoresAnInheritedRawNoteOutsideASubMake(): void
    {
        $this->installRecordingStub();

        [$status] = $this->publish([], ['NOTES_RAW' => 'stale note']);

        self::assertSame(0, $status);
        self::assertStringNotContainsString('stale note', $this->recordedNotes());
    }

    /**
     * Inline notes with dollar signs given on the command line arrive unchanged and make runs nothing from them.
     */
    #[Test]
    public function passesInlineNotesWithDollarSignsOfTheCommandLineUnchanged(): void
    {
        $this->installRecordingStub();

        $notes = 'Cost $HOME-ish, $$ and $(id) and $(shell touch executed-by-make)';

        [$status] = $this->publish(['NOTES=' . $notes]);

        self::assertSame(0, $status);
        self::assertStringEndsWith($notes . "\n", $this->recordedNotes());
        self::assertFileDoesNotExist($this->workDir . '/module/executed-by-make');
    }

    /**
     * Without the archive the target stops before anything is pushed, because a pushed tag cannot be removed.
     */
    #[Test]
    public function failsBeforeThePushWhenTheArchiveIsMissing(): void
    {
        $this->installPushRecordingGit('main');
        $this->installStub('gh', "#!/bin/sh\necho stub\n");

        unlink($this->workDir . '/module/' . $this->moduleName . '.zip');

        [$status, $output] = $this->publish();

        self::assertNotSame(0, $status);
        self::assertStringContainsString($this->moduleName . '.zip', $output);
        self::assertStringContainsString('on the tagged commit 9.9.9', $output);
        self::assertStringContainsString('make dist-smoke', $output);
        self::assertStringNotContainsString('RELEASE_PUBLISHED', $output);
        self::assertFileDoesNotExist($this->workDir . '/pushed');
    }

    /**
     * An archive that was built on another commit than the tagged one is not published, because it would carry the
     * tag of a different commit.
     */
    #[Test]
    public function failsBeforeThePushWhenHeadIsNotTheTaggedCommit(): void
    {
        $this->installPushRecordingGit('main', 'aaa111', 'bbb222');
        $this->installStub('gh', "#!/bin/sh\necho stub\n");

        [$status, $output] = $this->publish();

        self::assertNotSame(0, $status);
        self::assertStringContainsString('HEAD is not the commit that the tag 9.9.9 points at', $output);
        self::assertStringContainsString('make dist-smoke', $output);
        self::assertStringNotContainsString('RELEASE_PUBLISHED', $output);
        self::assertFileDoesNotExist($this->workDir . '/pushed');
        self::assertFileExists($this->workDir . '/module/' . $this->moduleName . '.zip');
    }

    /**
     * An archive that carries the stamp of another commit is not published, even when HEAD is the tagged commit,
     * because it was built before the checkout moved.
     */
    #[Test]
    public function failsBeforeThePushWhenTheArchiveWasBuiltOnAnotherCommit(): void
    {
        $this->installArchiveCommit('deadbeef');
        $this->installStub('gh', "#!/bin/sh\necho stub\n");

        [$status, $output] = $this->publish();

        self::assertNotSame(0, $status);
        self::assertStringContainsString('the archive was not built on the commit that the tag 9.9.9 points at', $output);
        self::assertStringContainsString('make dist-smoke', $output);
        self::assertStringNotContainsString('RELEASE_PUBLISHED', $output);
        self::assertFileDoesNotExist($this->workDir . '/pushed');
        self::assertFileExists($this->workDir . '/module/' . $this->moduleName . '.zip');
    }

    /**
     * The clean target removes the commit file that a failed dist leaves behind, together with the archive.
     */
    #[Test]
    public function cleanRemovesTheCommitFileOfAFailedDist(): void
    {
        file_put_contents($this->workDir . '/module/' . $this->moduleName . '.commit', "c0ffee\n");

        [$status, $output] = $this->runTarget('release-clean');

        self::assertSame(0, $status, $output);
        self::assertFileDoesNotExist($this->workDir . '/module/' . $this->moduleName . '.commit');
        self::assertFileDoesNotExist($this->workDir . '/module/' . $this->moduleName . '.zip');
    }

    /**
     * Without the release tag nothing is pushed, because there is no commit to compare HEAD with.
     */
    #[Test]
    public function failsBeforeThePushWhenTheTagDoesNotExist(): void
    {
        $this->installPushRecordingGit('main', 'aaa111', null);
        $this->installStub('gh', "#!/bin/sh\necho stub\n");

        [$status, $output] = $this->publish();

        self::assertNotSame(0, $status);
        self::assertStringContainsString('the tag 9.9.9 does not exist', $output);
        self::assertStringNotContainsString('RELEASE_PUBLISHED', $output);
        self::assertFileDoesNotExist($this->workDir . '/pushed');
    }

    /**
     * A release started on a branch other than main is refused, because the pushes name main literally.
     */
    #[Test]
    public function refusesAReleaseFromABranchOtherThanMain(): void
    {
        $this->installReleaseCheckStubs('GH-1');

        [$status, $output] = $this->check();

        self::assertNotSame(0, $status);
        self::assertStringContainsString("Error: releases are made from 'main' only", $output);
        self::assertStringNotContainsString('HEAD is detached', $output);
        self::assertStringNotContainsString('Release checks passed', $output);
    }

    /**
     * A release started on main passes the branch check.
     */
    #[Test]
    public function acceptsAReleaseFromMain(): void
    {
        $this->installReleaseCheckStubs('main');

        [$status, $output] = $this->check();

        self::assertSame(0, $status, $output);
        self::assertStringContainsString('Release checks passed for 9.9.9', $output);
    }

    /**
     * A node_modules tree with a file of another owner is refused before any build starts, and the refusal names
     * the command that removes the tree and installs it again. The id stub reports a user that owns nothing in
     * the work directory.
     */
    #[Test]
    #[DataProvider('targetsWithTheOwnerGuard')]
    public function refusesNodeModulesThatTheCallerDoesNotOwn(string $target): void
    {
        $this->installReleaseCheckStubs('main');
        $this->installIdStubOfAnotherUser();
        $this->createNodeModules();

        [$status, $output] = $this->runTarget($target);

        self::assertNotSame(0, $status);
        self::assertStringContainsString('make clean && make install', $output);
        self::assertStringContainsString('usual cause', $output);
        self::assertStringNotContainsString('fix-owner', $output);
        self::assertStringNotContainsString('unlink-chart-lib', $output);
        self::assertStringNotContainsString('Release checks passed', $output);
    }

    /**
     * A node_modules tree that belongs to the caller passes the owner guard.
     */
    #[Test]
    public function acceptsNodeModulesThatTheCallerOwns(): void
    {
        $this->installReleaseCheckStubs('main');
        $this->createNodeModules();

        [$status, $output] = $this->check();

        self::assertSame(0, $status, $output);
        self::assertStringContainsString('Release checks passed for 9.9.9', $output);
    }

    /**
     * Only the branch and the release tag reach the remote. A leftover annotated tag stays local, also when the git
     * setting that follows tags is on, because that setting and the tags option would publish it as well.
     */
    #[Test]
    public function publishesOnlyTheBranchAndTheReleaseTag(): void
    {
        $this->createRepositoryWithRemote();
        $this->installReleaseStateStub('');

        [$status, $output] = $this->publish();

        self::assertSame(0, $status, $output);
        self::assertSame(['refs/heads/main', 'refs/tags/9.9.9'], $this->remoteRefs());
    }

    /**
     * A refused push of the branch stops the publish before the tag is sent. The tag stays local, because a published
     * tag cannot be removed again, and the message names the way on.
     */
    #[Test]
    public function keepsTheTagLocalWhenThePushOfTheBranchIsRefused(): void
    {
        $this->createRepositoryWithRemote();
        $this->installRemoteThatRefuses('refs/heads/main');
        $this->installReleaseStateStub('');

        [$status, $output] = $this->publish();

        self::assertNotSame(0, $status);
        self::assertStringContainsString('the tag 9.9.9 stays local', $output);
        self::assertSame([], $this->remoteRefs());
    }

    /**
     * A refused push of the tag, after the branch was accepted, fails the target before a release is created. The
     * branch stays on the remote without the release tag, the tag stays local and the archive is kept for the rerun.
     */
    #[Test]
    public function keepsTheArchiveWhenThePushOfTheTagIsRefused(): void
    {
        $this->createRepositoryWithRemote();
        $this->installRemoteThatRefuses('refs/tags/9.9.9');
        $this->installReleaseStateStub('');

        [$status, $output] = $this->publish();

        self::assertNotSame(0, $status, $output);
        self::assertStringNotContainsString('RELEASE_PUBLISHED', $output);
        self::assertSame(['refs/heads/main'], $this->remoteRefs());
        self::assertFileDoesNotExist($this->workDir . '/gh-calls');
        self::assertFileExists($this->workDir . '/module/' . $this->moduleName . '.zip');
    }

    /**
     * The message after a refused push of the branch names the way on when the remote branch moved beyond the release
     * commit in the meantime, and those steps lead to a publish that succeeds. The local branch is checked out and moved
     * forward, the unchanged release tag is checked out again, and the second run pushes the tag of the release commit,
     * creates the release for that tag with the archive, which is still there at the time of the creation, and removes
     * the archive. The run may start on the branch or on the release tag, because the target accepts both.
     *
     * @param string $startingPoint The ref that is checked out when the first run starts
     */
    #[Test]
    #[DataProvider('startingPointsOfTheRecovery')]
    public function namesTheStepsThatLeadToAPublishWhenTheRemoteBranchMovedOn(string $startingPoint): void
    {
        $this->createRepositoryWithRemote();
        $this->installReleaseStateStub('');

        $module = $this->workDir . '/module';

        $this->git(['push', '--quiet', '--no-follow-tags', 'origin', 'main'], $module);
        $this->moveTheRemoteBranchBeyondTheReleaseCommit();
        $this->git(['-c', 'advice.detachedHead=false', 'checkout', '--quiet', $startingPoint], $module);

        [$status, $output] = $this->publish();

        self::assertNotSame(0, $status, $output);
        self::assertStringContainsString('git checkout main', $output);
        self::assertStringContainsString('git merge --ff-only origin/main', $output);
        self::assertStringContainsString('git checkout 9.9.9', $output);
        self::assertSame(['refs/heads/main'], $this->remoteRefs());

        $this->git(['checkout', '--quiet', 'main'], $module);
        $this->git(['fetch', '--quiet', 'origin'], $module);
        $this->git(['merge', '--quiet', '--ff-only', 'origin/main'], $module);
        $this->git(['-c', 'advice.detachedHead=false', 'checkout', '--quiet', '9.9.9'], $module);

        [$status, $output] = $this->publish();

        self::assertSame(0, $status, $output);
        self::assertSame(['refs/heads/main', 'refs/tags/9.9.9'], $this->remoteRefs());
        self::assertSame(['release view', 'release create'], $this->releaseCalls());
        $this->assertLookupAskedForTheDraftStateOfTheTag();
        $this->assertReleaseCreatedForTheTagWithTheArchive();
        $this->assertArchiveExistedWhenTheReleaseWasCreated();
        self::assertFileDoesNotExist($this->workDir . '/module/' . $this->moduleName . '.zip');
    }

    /**
     * A refused push of the bumped branch stops the target with a message and leaves the bump commit local. The new
     * commit sits on the commit that the run started from, and the remote holds nothing.
     */
    #[Test]
    public function stopsWithAMessageWhenThePushOfTheBumpIsRefused(): void
    {
        $this->createRepositoryWithRemote();
        $this->installRemoteThatRefuses('refs/heads/main');
        $this->installStub('npm', "#!/bin/sh\nexit 0\n");

        $module = $this->workDir . '/module';
        $before = $this->git(['rev-parse', 'HEAD'], $module);

        [$status, $output] = $this->runTarget('release-bump');

        self::assertNotSame(0, $status);
        self::assertStringContainsString('the bump commit stays local', $output);
        self::assertSame([], $this->remoteRefs());
        self::assertNotSame($before, $this->git(['rev-parse', 'HEAD'], $module));
        self::assertSame($before, $this->git(['rev-parse', 'HEAD~1'], $module));
        self::assertStringStartsWith('Bump version to', $this->git(['log', '-1', '--format=%s'], $module));
    }

    /**
     * The bump commit carries a sign-off, because a repository that checks the developer certificate of origin
     * reports an unsigned commit on the default branch.
     */
    #[Test]
    public function signsOffTheBumpCommit(): void
    {
        $this->createRepositoryWithRemote();
        $this->installStub('npm', "#!/bin/sh\nexit 0\n");

        [$status, $output] = $this->runTarget('release-bump');

        self::assertSame(0, $status, $output);
        self::assertStringContainsString(
            'Signed-off-by: Release Test <release-test@example.invalid>',
            $this->git(['log', '-1', '--format=%B'], $this->workDir . '/module')
        );
    }

    /**
     * The release commit carries a sign-off, because a repository that checks the developer certificate of origin
     * reports an unsigned commit on the default branch. The target makes the commit before it builds the archive, which
     * needs the real toolchain, so the run ends at that step and the test reads the commit that it made before.
     */
    #[Test]
    public function signsOffTheReleaseCommit(): void
    {
        $this->createRepositoryWithRemote();
        $this->installStub('npm', "#!/bin/sh\nexit 0\n");
        $this->installStub('composer', "#!/bin/sh\nexit 0\n");
        $this->installStub('gh', "#!/bin/sh\nexit 0\n");

        $this->runTarget('release-prepare', '9.9.10');

        $message = $this->git(['log', '-1', '--format=%B'], $this->workDir . '/module');

        self::assertStringStartsWith('Release 9.9.10', $message);
        self::assertStringContainsString('Signed-off-by: Release Test <release-test@example.invalid>', $message);
    }

    /**
     * A version that does not have the release format stops the publish before anything is sent and before a release
     * is created, also when a tag of that name sits on HEAD. An empty version has no tag to name.
     */
    #[Test]
    #[DataProvider('malformedVersions')]
    public function refusesAMalformedVersionBeforeAnythingIsSent(string $version): void
    {
        $this->createRepositoryWithRemote();
        $this->installReleaseStateStub('');

        if ($version !== '') {
            $this->git(['tag', '-a', $version, '-m', 'Malformed tag'], $this->workDir . '/module');
        }

        [$status, $output] = $this->publish(['VERSION=' . $version]);

        self::assertNotSame(0, $status);
        self::assertStringContainsString('VERSION must be semver', $output);
        self::assertStringNotContainsString('does not exist', $output);
        self::assertStringNotContainsString('Pushing to GitHub', $output);
        self::assertSame([], $this->remoteRefs());
        self::assertFalse(is_file($this->workDir . '/gh-calls'));
    }

    /**
     * A version that names no local tag fails before anything is sent.
     */
    #[Test]
    #[DataProvider('versionsWithoutALocalTag')]
    public function sendsNothingWhenTheVersionNamesNoLocalTag(string $version): void
    {
        $this->createRepositoryWithRemote();
        $this->installReleaseStateStub('');

        [$status, $output] = $this->publish(['VERSION=' . $version]);

        self::assertNotSame(0, $status);
        self::assertStringContainsString('the tag ' . $version . ' does not exist, nothing was pushed', $output);
        self::assertStringNotContainsString('HEAD is not the commit', $output);
        self::assertSame([], $this->remoteRefs());
    }

    /**
     * The development bump publishes the branch alone. The leftover annotated tag and the release tag stay local,
     * also when the git setting that follows tags is on.
     */
    #[Test]
    public function publishesOnlyTheBranchWhenTheVersionIsBumped(): void
    {
        $this->createRepositoryWithRemote();
        $this->installStub('npm', "#!/bin/sh\nexit 0\n");

        [$status, $output] = $this->runTarget('release-bump');

        self::assertSame(0, $status, $output);
        self::assertSame(['refs/heads/main'], $this->remoteRefs());
    }

    /**
     * A version that is not a release version stops the bump before anything is committed or sent.
     */
    #[Test]
    public function sendsNothingWhenTheBumpVersionIsEmpty(): void
    {
        $this->createRepositoryWithRemote();
        $this->installStub('npm', "#!/bin/sh\nexit 0\n");

        [$status, $output] = $this->runTarget('release-bump', '');

        self::assertNotSame(0, $status);
        self::assertStringContainsString('VERSION must be semver', $output);
        self::assertSame([], $this->remoteRefs());
    }

    /**
     * A version without the release format stops the check, and the message names the format.
     */
    #[Test]
    #[DataProvider('malformedNonEmptyVersions')]
    public function releaseCheckRefusesAMalformedVersion(string $version): void
    {
        $this->installReleaseCheckStubs('main');

        [$status, $output] = $this->runTarget('release-check', $version);

        self::assertNotSame(0, $status);
        self::assertStringContainsString('VERSION must be semver', $output);
        self::assertStringNotContainsString('Release checks passed', $output);
    }

    /**
     * A version that has the release format passes the release check, also when a component is zero or has several
     * digits. The check ends with its success message, so a target that stops before the format check fails the test.
     */
    #[Test]
    #[DataProvider('validVersions')]
    public function releaseCheckAcceptsTheFormatOfAValidVersion(string $version): void
    {
        $this->installReleaseCheckStubs('main');

        [$status, $output] = $this->runTarget('release-check', $version);

        self::assertSame(0, $status);
        self::assertStringContainsString('Release checks passed for ' . $version, $output);
        self::assertStringNotContainsString('VERSION must be semver', $output);
    }

    /**
     * Provides versions that have the release format and are not refused for it.
     *
     * @return array<string, array{string}> The version by description
     */
    public static function validVersions(): array
    {
        return [
            'zero major'          => ['0.1.1'],
            'zero minor'          => ['1.0.1'],
            'zero patch'          => ['1.1.0'],
            'zero components'     => ['0.0.1'],
            'several digits each' => ['10.20.30'],
        ];
    }

    /**
     * A version without the release format stops the bump before anything is changed, committed or sent.
     */
    #[Test]
    #[DataProvider('malformedNonEmptyVersions')]
    public function releaseBumpRefusesAMalformedVersion(string $version): void
    {
        $this->createRepositoryWithRemote();
        $this->installStub('npm', "#!/bin/sh\nexit 0\n");

        $headBefore    = $this->git(['rev-parse', 'HEAD'], $this->workDir . '/module');
        $changesBefore = $this->git(['status', '--porcelain'], $this->workDir . '/module');

        [$status, $output] = $this->runTarget('release-bump', $version);

        self::assertNotSame(0, $status);
        self::assertStringContainsString('VERSION must be semver', $output);
        self::assertSame($headBefore, $this->git(['rev-parse', 'HEAD'], $this->workDir . '/module'));
        self::assertSame($changesBefore, $this->git(['status', '--porcelain'], $this->workDir . '/module'));
        self::assertSame([], $this->remoteRefs());
    }

    /**
     * Provides the versions that are not empty and do not have the release format.
     *
     * @return array<string, array{string}> The version by description
     */
    public static function malformedNonEmptyVersions(): array
    {
        return array_filter(
            self::malformedVersions(),
            static fn (array $case): bool => $case[0] !== '',
        );
    }

    /**
     * Provides the versions for which the module has no local tag.
     *
     * @return array<string, array{string}> The version by description
     */
    public static function versionsWithoutALocalTag(): array
    {
        return [
            'version without a tag' => ['7.7.7'],
        ];
    }

    /**
     * Provides versions that do not have the release format.
     *
     * @return array<string, array{string}> The version by description
     */
    public static function malformedVersions(): array
    {
        return [
            'empty version'       => [''],
            'v prefix'            => ['v9.9.9'],
            'pre-release suffix'  => ['9.9.9-rc1'],
            'v prefix and suffix' => ['v9.9.9-rc1'],
            'two numbers'         => ['9.9'],
            'four numbers'        => ['9.9.9.9'],
            'leading zero major'  => ['01.2.3'],
            'leading zero minor'  => ['1.02.3'],
            'leading zero patch'  => ['1.2.03'],
        ];
    }

    /**
     * Provides the refs that the first run of the publish target may start on. The branch is the usual start, and the
     * release tag is the one that the message of the target about a mismatched HEAD leads to.
     *
     * @return array<string, array{string}> The ref by description
     */
    public static function startingPointsOfTheRecovery(): array
    {
        return [
            'the branch'      => ['main'],
            'the release tag' => ['9.9.9'],
        ];
    }

    /**
     * Provides the targets that refuse a node_modules tree with files of another owner.
     *
     * @return array<string, array{string}> The target name by target name
     */
    public static function targetsWithTheOwnerGuard(): array
    {
        return [
            'release-check'   => ['release-check'],
            'release-dry-run' => ['release-dry-run'],
        ];
    }

    /**
     * Installs an id stub that reports the user after the caller as the current user, so that every file the
     * caller owns counts as a file of another owner, whatever user runs the test. Every other call goes to the real id.
     */
    private function installIdStubOfAnotherUser(): void
    {
        $realId = trim((string) shell_exec('command -v id'));

        $this->installStub(
            'id',
            "#!/bin/sh\ncase \"\$1\" in -u) echo \$((\$($realId -u) + 1)) ;; *) exec $realId \"\$@\" ;; esac\n"
        );
    }

    /**
     * Creates a node_modules directory with one file in the module, owned by the user who runs the test.
     */
    private function createNodeModules(): void
    {
        mkdir($this->workDir . '/module/node_modules', 0o777, true);

        file_put_contents($this->workDir . '/module/node_modules/package', 'content');
    }

    /**
     * Replaces the git stub with the real git and turns the module into a repository with a bare remote. The leftover
     * annotated tag sits on the first commit, the release tag on HEAD, and the git setting that follows tags is on. The
     * archive carries the commit that HEAD is on, and the files that the bump target edits are committed.
     */
    private function createRepositoryWithRemote(): void
    {
        unlink($this->workDir . '/bin/git');

        $module = $this->workDir . '/module';

        $this->git(['init', '--quiet', '--bare', $this->workDir . '/remote.git'], $this->workDir);
        $this->git(['init', '--quiet', '--initial-branch=main'], $module);
        $this->git(['config', 'user.name', 'Release Test'], $module);
        $this->git(['config', 'user.email', 'release-test@example.invalid'], $module);
        $this->git(['config', 'commit.gpgSign', 'false'], $module);
        $this->git(['config', 'tag.gpgSign', 'false'], $module);
        $this->git(['config', 'push.followTags', 'true'], $module);
        $this->git(['remote', 'add', 'origin', $this->workDir . '/remote.git'], $module);

        mkdir($module . '/src', 0o777, true);
        mkdir($module . '/resources/js', 0o777, true);

        file_put_contents($module . '/src/Module.php', "<?php\nconst CUSTOM_VERSION = '9.9.9';\n");
        file_put_contents($module . '/package.json', "{\"version\": \"9.9.9\"}\n");
        file_put_contents($module . '/package-lock.json', "{}\n");
        file_put_contents($module . '/composer.json', "{\"require\": {\"fisharebest/webtrees\": \"~0.0.0\"}}\n");
        file_put_contents($module . '/resources/js/app.js', "bundle\n");

        $this->git(['add', 'src', 'package.json', 'package-lock.json', 'composer.json', 'resources'], $module);
        $this->git(['commit', '--quiet', '-m', 'First commit'], $module);
        $this->git(['tag', '-a', '8.8.8', '-m', 'Leftover tag'], $module);

        file_put_contents($module . '/src/Module.php', "<?php\nconst CUSTOM_VERSION = '9.9.9';\n// release\n");

        $this->git(['add', 'src'], $module);
        $this->git(['commit', '--quiet', '-m', 'Release commit'], $module);
        $this->git(['tag', '-a', '9.9.9', '-m', 'Release tag'], $module);

        $this->installArchiveCommit($this->git(['rev-parse', 'HEAD'], $module));
    }

    /**
     * Runs the real git and fails the test when the command fails.
     *
     * @param list<string> $arguments The arguments of the git command
     * @param string       $directory The directory to run it in
     *
     * @return string The trimmed output
     */
    private function git(array $arguments, string $directory): string
    {
        [$status, $output] = $this->processRunner->execute(
            ['git', ...$arguments],
            $directory,
            ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'HOME' => $this->workDir]
        );

        self::assertSame(0, $status, $output);

        return trim($output);
    }

    /**
     * Makes the bare remote refuse every update of the given ref, the way a ruleset that waits for scan results does
     * for the branch. The check runs per ref, so the update of the other ref in the same push would pass. A hook that
     * sees the whole push would refuse both and could not tell a combined push of branch and tag from two separate
     * pushes.
     *
     * @param string $ref The full name of the ref to refuse, for example refs/heads/main
     */
    private function installRemoteThatRefuses(string $ref): void
    {
        $hook = $this->workDir . '/remote.git/hooks/update';

        self::assertNotFalse(
            file_put_contents(
                $hook,
                "#!/bin/sh\nif [ \"\$1\" = " . $ref . " ]; then\n    echo 'refused by test' >&2\n    exit 1\nfi\nexit 0\n"
            )
        );

        self::assertTrue(chmod($hook, 0o755));
    }

    /**
     * Adds a commit to the branch of the bare remote through a second clone, the way a merge by someone else does after
     * the release commit reached the branch.
     */
    private function moveTheRemoteBranchBeyondTheReleaseCommit(): void
    {
        $clone = $this->workDir . '/other';

        $this->git(['clone', '--quiet', '--branch', 'main', $this->workDir . '/remote.git', $clone], $this->workDir);
        $this->git(['config', 'user.name', 'Other Author'], $clone);
        $this->git(['config', 'user.email', 'other@example.invalid'], $clone);
        $this->git(['config', 'commit.gpgSign', 'false'], $clone);
        $this->git(['commit', '--quiet', '--allow-empty', '-m', 'Later commit'], $clone);
        $this->git(['push', '--quiet', 'origin', 'main'], $clone);
    }

    /**
     * Lists the refs that the bare remote holds.
     *
     * @return list<string> The ref names in the order of git
     */
    private function remoteRefs(): array
    {
        $refs = $this->git(['for-each-ref', '--format=%(refname)'], $this->workDir . '/remote.git');

        return $refs === '' ? [] : explode("\n", $refs);
    }

    /**
     * Installs a git stub that records every push and reports the given branch as checked out. The short form of the
     * ref answers with the ambiguous name that git prints when a tag has the name of the branch, so only a check of
     * the full ref passes for main. HEAD and the release tag point at the given commits, and a null tag commit
     * stands for a tag that does not exist. The tag is annotated, so only a reference that is dereferenced with
     * ^{commit} answers with the commit, and the plain reference answers with the id of the tag object.
     *
     * @param string      $branch     The branch that is checked out
     * @param string      $headCommit The commit that HEAD points at
     * @param string|null $tagCommit  The commit that the release tag points at, or null without the tag
     */
    private function installPushRecordingGit(
        string $branch,
        string $headCommit = 'c0ffee',
        ?string $tagCommit = 'c0ffee',
    ): void {
        $tagAnswer    = $tagCommit === null ? 'exit 1' : "echo '$tagCommit'";
        $objectAnswer = $tagCommit === null ? 'exit 1' : "echo 'a77ac4ed'";

        $this->installStub(
            'git',
            "#!/bin/sh\n"
            . "case \"\$1\" in\n"
            . "  push) echo \"\$*\" >> \"$this->workDir/pushed\"; exit 0 ;;\n"
            . "  symbolic-ref) case \"\$*\" in *--quiet*) exit 0 ;; *--short*) echo 'heads/$branch' ;; *) echo 'refs/heads/$branch' ;; esac; exit 0 ;;\n"
            . "  rev-parse) case \"\$*\" in *refs/tags/*{commit}*) $tagAnswer ;; *refs/tags/*) $objectAnswer ;; *) echo '$headCommit' ;; esac; exit 0 ;;\n"
            . "  *) exit 0 ;;\n"
            . "esac\n"
        );
    }

    /**
     * Installs an unzip stub that reports the given commit as the comment of the archive, the way the dist target
     * stamps it. The stub answers the comment flag only, so a recipe that reads the archive with other flags gets
     * an error and no commit.
     *
     * @param string $commit The commit that the stub reports as the comment of the archive
     */
    private function installArchiveCommit(string $commit): void
    {
        $this->installStub(
            'unzip',
            "#!/bin/sh\n"
            . "case \"\$1\" in\n"
            . "  -z) echo 'Archive:  module.zip'; echo '$commit' ;;\n"
            . "  *) echo \"unzip: unexpected arguments: \$*\" >&2; exit 2 ;;\n"
            . "esac\n"
        );
    }

    /**
     * Installs stubs for every tool that release-check asks for, with git on the given branch.
     */
    private function installReleaseCheckStubs(string $branch): void
    {
        $this->installPushRecordingGit($branch);

        foreach (['node', 'npm', 'composer', 'jq', 'zip', 'unzip', 'gh', 'sed', 'php'] as $tool) {
            $this->installStub($tool, "#!/bin/sh\nexit 0\n");
        }
    }

    /**
     * @return array{int, string}
     */
    private function check(): array
    {
        return $this->runTarget('release-check');
    }

    /**
     * Runs a release target of the module with the stubs first on the path.
     *
     * @param string $target  The make target to run
     * @param string $version The version to pass, an empty string for no version
     *
     * @return array{int, string} The exit status and the output of make
     */
    private function runTarget(string $target, string $version = '9.9.9'): array
    {
        return $this->processRunner->execute(
            ['make', $target, 'VERSION=' . $version],
            $this->workDir . '/module',
            [
                'PATH'   => $this->workDir . '/bin:/usr/local/bin:/usr/bin:/bin',
                'TMPDIR' => $this->workDir . '/tmp',
                'HOME'   => $this->workDir,
            ]
        );
    }

    /**
     * @return list<string>
     */
    private function leftoverTemporaryFiles(): array
    {
        $entries = scandir($this->workDir . '/tmp');

        self::assertIsArray($entries);

        return array_values(array_diff($entries, ['.', '..']));
    }

    private function installStub(string $name, string $script): void
    {
        self::assertTrue(is_dir($this->workDir . '/bin'));

        file_put_contents($this->workDir . '/bin/' . $name, $script);
        chmod($this->workDir . '/bin/' . $name, 0o755);
    }

    /**
     * Installs a gh stub that logs every call and answers the lookup of the release of the tag.
     *
     * @param string $lookupReply  What the lookup prints, an empty string for a tag without a release
     * @param int    $deleteStatus The exit status of the delete call
     */
    private function installReleaseStateStub(string $lookupReply, int $deleteStatus = 0): void
    {
        $lookup = $lookupReply === '' ? 'exit 1' : 'echo ' . $lookupReply . '; exit 0';

        $this->installStub(
            'gh',
            "#!/bin/sh\n"
            . "echo \"\$*\" >> \"$this->workDir/gh-calls\"\n"
            . "if [ \"\$1 \$2\" = 'release view' ]; then " . $lookup . "; fi\n"
            . "if [ \"\$1 \$2\" = 'release delete' ]; then exit " . $deleteStatus . "; fi\n"
            . "if [ \"\$1 \$2\" = 'release create' ]; then\n"
            . "  for last in \"\$@\"; do :; done\n"
            . "  if [ -f \"\$last\" ]; then echo present; else echo missing; fi >> \"$this->workDir/archive-at-creation\"\n"
            . "fi\n"
            . "if [ \"\$1\" = release ]; then exit 0; fi\n"
            . "echo stub\n"
        );
    }

    /**
     * The lookup asks for the draft state of the tag under test.
     */
    private function assertLookupAskedForTheDraftStateOfTheTag(): void
    {
        self::assertStringContainsString("release view 9.9.9 --json isDraft --jq .isDraft\n", $this->ghCalls());
    }

    /**
     * The creation names the tag under test and takes the archive as its last argument, so that another tag or
     * another archive would not pass.
     */
    private function assertReleaseCreatedForTheTagWithTheArchive(): void
    {
        self::assertMatchesRegularExpression(
            '/^release create 9\.9\.9 --title 9\.9\.9 --notes-file .+ --target main ' . preg_quote($this->moduleName . '.zip', '/') . '$/m',
            $this->ghCalls()
        );
    }

    /**
     * The archive that the creation names was still there when the stub was called, so that an upload could use it.
     * The stub records that state at the time of the call, because the absence check after the run cannot tell it.
     */
    private function assertArchiveExistedWhenTheReleaseWasCreated(): void
    {
        $record = file_get_contents($this->workDir . '/archive-at-creation');

        self::assertSame("present\n", $record);
    }

    /**
     * Returns the gh calls that the stub logged.
     */
    private function ghCalls(): string
    {
        $log = file_get_contents($this->workDir . '/gh-calls');

        self::assertIsString($log);

        return $log;
    }

    /**
     * Returns the first two words of every release call of gh, in call order.
     *
     * @return list<string>
     */
    private function releaseCalls(): array
    {
        $calls = [];

        foreach (explode("\n", trim($this->ghCalls())) as $line) {
            if (str_starts_with($line, 'release ')) {
                $calls[] = implode(' ', array_slice(explode(' ', $line), 0, 2));
            }
        }

        return $calls;
    }

    /**
     * Installs a gh stub that keeps the notes file of the release it is asked to create.
     */
    private function installRecordingStub(): void
    {
        $this->installStub(
            'gh',
            "#!/bin/sh\n"
            . "if [ \"\$1\" = release ]; then\n"
            . "  while [ \$# -gt 0 ]; do\n"
            . "    if [ \"\$1\" = --notes-file ]; then cat \"\$2\" > \"$this->workDir/recorded-notes\"; fi\n"
            . "    shift\n"
            . "  done\n"
            . "  exit 0\n"
            . "fi\n"
            . "echo stub\n"
        );
    }

    /**
     * Returns the notes text that the recording stub received.
     */
    private function recordedNotes(): string
    {
        $notes = file_get_contents($this->workDir . '/recorded-notes');

        self::assertIsString($notes);

        return $notes;
    }

    /**
     * @param list<string>          $arguments   Further arguments of the make call.
     * @param array<string, string> $environment Further variables of the environment of the make call.
     *
     * @return array{int, string}
     */
    private function publish(array $arguments = [], array $environment = []): array
    {
        return $this->processRunner->execute(
            ['make', 'release-publish', 'VERSION=9.9.9', ...$arguments],
            $this->workDir . '/module',
            [
                'PATH'   => $this->workDir . '/bin:/usr/local/bin:/usr/bin:/bin',
                'TMPDIR' => $this->workDir . '/tmp',
                'HOME'   => $this->workDir,
                ...$environment,
            ]
        );
    }
}
