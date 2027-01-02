<?php

namespace SilverStripe\VendorPlugin;

use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Util\Filesystem;
use LogicException;
use SilverStripe\VendorPlugin\Methods\ExposeMethod;

/**
 * Represents a library being installed
 */
class Library
{
    const TRIM_CHARS = '/\\';

    /**
     * Hard-coded 'public' web-root folder
     */
    const PUBLIC_PATH = 'public';

    /**
     * Default folder where vendor resources will be exposed.
     */
    const DEFAULT_RESOURCES_DIR = '_resources';

    /**
     * Project root
     *
     * @var string
     */
    protected $basePath = null;

    /**
     * Install path of this library (symlinks resolved; used as the source when
     * exposing resources and when reading composer.json)
     *
     * @var string
     */
    protected $path = null;

    /**
     * Composer install location of this library, with the final path component left
     * unresolved so a symlinked path repository keeps its install path (e.g.
     * vendor/<name>) rather than its symlink target. Used to build the public path.
     *
     * @var string
     */
    private $installPath = null;

    /**
     * Build a vendor module library
     *
     * @param string $basePath Project root folder
     * @param string $libraryPath Path to this library
     * @param string $name Composer name of this library
     */
    public function __construct(
        $basePath,
        $libraryPath,
        $name = null
    ) {
        $filesystem = new Filesystem();
        $this->basePath = realpath($basePath ?? '');
        $this->path = realpath($libraryPath ?? '');

        // Resolve the install path WITHOUT following a final-level symlink. For a path
        // repository installed with "symlink": true, realpath() resolves to the symlink
        // target (the module's source directory), which lies outside the project; that
        // makes getRelativePath() return a mangled path and the exposed resources end up
        // somewhere other than vendor/<name>, so the URLs the framework generates 404.
        // Resolving only the parent keeps the install location under the project while
        // still canonicalising any symlinks higher up the tree.
        $libraryPath = $libraryPath ?? '';
        $parentPath = realpath(dirname($libraryPath));
        $this->installPath = $parentPath
            ? $filesystem->normalizePath($parentPath . '/' . basename($libraryPath))
            : $filesystem->normalizePath($libraryPath);

        $this->name = $name;
    }

    /**
     * Module name
     *
     * @var string
     */
    protected $name = null;

    /**
     * Get module name
     *
     * @return string
     */
    public function getName()
    {
        if ($this->name) {
            return $this->name;
        }
        // Get from composer
        $json = $this->getJson();

        if (isset($json['name'])) {
            $this->name = $json['name'];
        }
        return $this->name;
    }

    /**
     * Get type of library
     *
     * @return string
     */
    public function getType()
    {
        // Get from composer
        $json = $this->getJson();
        if (isset($json['type'])) {
            return $json['type'];
        }
        return 'module';
    }

    /**
     * Get path to base project for this module
     *
     * @return string Path with no trailing slash E.g. /var/www/
     */
    public function getBasePath()
    {
        return $this->basePath;
    }

    /**
     * Get base path to expose all libraries to
     *
     * @return string Path with no trailing slash E.g. /var/www/public/_resources
     */
    public function getBasePublicPath()
    {
        $projectPath = $this->getBasePath();
        $resourceDir = $this->getResourcesDir();
        $publicPath = Util::joinPaths($projectPath, Library::PUBLIC_PATH, $resourceDir);
        return $publicPath;
    }

    /**
     * Get path for this module
     *
     * @return string Path with no trailing slash E.g. /var/www/vendor/silverstripe/module
     */
    public function getPath()
    {
        return $this->path;
    }

    /**
     * Get path relative to base dir.
     * If module path is base this will be empty string
     *
     * @return string Path with trimmed slashes. E.g. vendor/silverstripe/module.
     * This will be empty for the base project.
     */
    public function getRelativePath()
    {
        if ($this->basePath === $this->path) {
            return '';
        }

        $filesystem = new Filesystem();
        $basePath = $filesystem->normalizePath($this->basePath ?: '');

        return trim(substr($this->installPath ?? '', strlen($basePath)), Library::TRIM_CHARS ?? '');
    }

    /**
     * Get base path to map resources for this module
     *
     * @return string Path with trimmed slashes. E.g. /var/www/public/_resources/vendor/silverstripe/module
     */
    public function getPublicPath()
    {
        $relativePath = $this->getRelativePath();

        return Util::joinPaths($this->getBasePublicPath(), $relativePath);
    }

    /**
     * Cache of composer.json content
     *
     * @var array
     */
    protected $json = [];

    /**
     * Get json content for this module from composer.json
     *
     * @return array
     */
    protected function getJson()
    {
        if ($this->json) {
            return $this->json;
        }
        $composer = Util::joinPaths($this->getPath(), 'composer.json');
        if (!file_exists($composer ?? '')) {
            return [];
        }
        $file = new JsonFile($composer);
        $this->json = $file->read();
        return $this->json;
    }

    /**
     * Determine if this module should be exposed.
     *
     * @return bool
     */
    public function requiresExpose()
    {
        // Don't expose if no folders configured
        if (!$this->getExposedFolders()) {
            return false;
        }

        return true;
    }

    /**
     * Expose all web accessible paths for this module
     *
     * @param ExposeMethod $method
     */
    public function exposePaths(ExposeMethod $method)
    {
        // No-op if exposure not necessary for this configuration
        if (!$this->requiresExpose()) {
            return;
        }
        $folders = $this->getExposedFolders();
        $sourcePath = $this->getPath();
        $targetPath = $this->getPublicPath();
        foreach ($folders as $folder) {
            // Get paths for this folder and delegate to expose method
            $folderSourcePath = Util::joinPaths($sourcePath, $folder);
            $folderTargetPath = Util::joinPaths($targetPath, $folder);
            $method->exposeDirectory($folderSourcePath, $folderTargetPath);
        }
    }

    /**
     * Get name of all folders to expose (relative to module root)
     *
     * @return array
     */
    public function getExposedFolders()
    {
        $data = $this->getJson();

        // Get all dirs to expose
        if (empty($data['extra']['expose'])) {
            return [];
        }
        $expose = $data['extra']['expose'];

        // Validate all paths are safe
        foreach ($expose as $exposeFolder) {
            if (!$this->validateFolder($exposeFolder)) {
                throw new LogicException("Invalid module folder " . $exposeFolder);
            }
        }
        return $expose;
    }

    /**
     * Validate the given folder is allowed
     *
     * @param string $exposeFolder Relative folder name to check
     * @return bool
     */
    protected function validateFolder($exposeFolder)
    {
        if (strstr($exposeFolder ?? '', '.')) {
            return false;
        }
        if (strpos($exposeFolder ?? '', '/') === 0) {
            return false;
        }
        if (strpos($exposeFolder ?? '', '\\') === 0) {
            return false;
        }
        return true;
    }

    /**
     * Determine the name of the folder where vendor module's resources will be exposed. e.g. `_resources`
     * @throws LogicException
     * @return string
     */
    public function getResourcesDir()
    {
        $rootComposerFile = $this->getBasePath() . '/composer.json';
        $rootProject = new JsonFile($rootComposerFile, null, new NullIO());

        if (!$rootProject->exists()) {
            return Library::DEFAULT_RESOURCES_DIR;
        }

        $rootProjectData = $rootProject->read();
        $resourcesDir = isset($rootProjectData['extra']['resources-dir'])
            ? $rootProjectData['extra']['resources-dir']
            : Library::DEFAULT_RESOURCES_DIR;


        if (preg_match('/^[_\-a-z0-9]+$/i', $resourcesDir ?? '')) {
            return $resourcesDir;
        }

        throw new LogicException(sprintf(
            'Resources dir error: "%s" is not a valid resources directory name. Update the ' .
            '`extra.resources-dir` key in your composer.json file',
            $resourcesDir
        ));
    }
}
