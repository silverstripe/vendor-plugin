<?php

namespace SilverStripe\VendorPlugin\Tests;

use PHPUnit\Framework\TestCase;
use SilverStripe\VendorPlugin\Library;

/**
 * Coverage for the public/relative path a library exposes under, in particular that a
 * path repository installed via a symlink is still exposed under its Composer install
 * location (vendor/<name>) rather than the symlink target.
 */
class LibraryTest extends TestCase
{
    /**
     * @var string
     */
    private $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/vendor-plugin-' . uniqid();
        mkdir($this->root . '/project/vendor/acme', 0777, true);
        mkdir($this->root . '/outside-source/my-module', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->deleteTree($this->root);
        parent::tearDown();
    }

    public function testSymlinkedPathRepositoryExposesUnderInstallLocation(): void
    {
        $project = $this->root . '/project';
        $source = $this->root . '/outside-source/my-module';
        $install = $project . '/vendor/acme/my-module';

        // Composer installs a "symlink": true path repo by symlinking the install
        // location to the module's source directory, which here lives outside the project.
        symlink($source, $install);

        $library = new Library($project, $install);

        // Target/relative path must follow the install location, not the symlink target.
        $this->assertSame('vendor/acme/my-module', $library->getRelativePath());
        $this->assertStringEndsWith(
            '/public/_resources/vendor/acme/my-module',
            $library->getPublicPath()
        );

        // The source path (used for reading composer.json and exposing files) must still
        // resolve to the real module directory.
        $this->assertSame(realpath($source), $library->getPath());
    }

    public function testCopiedPathRepositoryExposesUnderInstallLocation(): void
    {
        $project = $this->root . '/project';
        // "symlink": false copies the module into the install location directly.
        $install = $project . '/vendor/acme/my-module';
        mkdir($install, 0777, true);

        $library = new Library($project, $install);

        $this->assertSame('vendor/acme/my-module', $library->getRelativePath());
    }

    public function testRootPackageHasEmptyRelativePath(): void
    {
        $project = $this->root . '/project';
        $library = new Library($project, $project);

        $this->assertSame('', $library->getRelativePath());
    }

    public function testSymlinkedRootPackageHasEmptyRelativePath(): void
    {
        $project = $this->root . '/project';
        $current = $this->root . '/current-release-link';
        symlink($project, $current);

        $library = new Library($current, $current);

        $this->assertSame('', $library->getRelativePath());
        $this->assertStringEndsWith('/project/public/_resources', rtrim($library->getPublicPath(), '/'));
    }

    public function testBasePathRetainsRealpathRepresentation(): void
    {
        $project = $this->root . '/project';
        $library = new Library($project, $project);

        $this->assertSame(realpath($project), $library->getBasePath());
    }

    public function testBasePathRetainsRealpathFailure(): void
    {
        $missingProject = $this->root . '/missing-project';
        $library = new Library($missingProject, $missingProject);

        $this->assertFalse($library->getBasePath());
    }

    private function deleteTree(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->deleteTree($path . '/' . $entry);
        }
        @rmdir($path);
    }
}
