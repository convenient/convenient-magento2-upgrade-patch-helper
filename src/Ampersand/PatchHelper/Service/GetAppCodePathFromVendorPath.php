<?php

namespace Ampersand\PatchHelper\Service;

use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Patchfile\Entry as PatchEntry;

class GetAppCodePathFromVendorPath
{
    /**
     * @var Magento2Instance
     */
    protected $m2;

    /** @var array<string, string|null> */
    private $originalModules = [];

    /**
     * @param Magento2Instance $m2
     */
    public function __construct(Magento2Instance $m2)
    {
        $this->m2 = $m2;
    }

    /**
     * @param PatchEntry $patchEntry
     * @return string
     */
    public function getAppCodePathFromVendorPath(PatchEntry $patchEntry)
    {
        foreach ($patchEntry->getLookupPaths() as $path) {
            $mapped = $this->getRegisteredPath($path);
            if ($mapped !== '') {
                return $mapped;
            }
        }
        return $patchEntry->fileWasRemoved() ? $this->getOriginalModulePath($patchEntry) : '';
    }

    /** Map a project-relative path using Magento's registered modules, libraries and themes. */
    private function getRegisteredPath(string $path): string
    {
        $isMagentoExtendable = false;

        foreach ($this->m2->getListOfPathsToModules() as $modulePath => $moduleName) {
            if (str_starts_with($path, $modulePath)) {
                $pathToUse = $modulePath;
                list($namespace, $module) = explode('_', $moduleName);
                $isMagentoExtendable = true;
                break;
            }
        }
        unset($moduleName, $modulePath);

        foreach ($this->m2->getListOfPathsToLibrarys() as $libraryPath => $libraryName) {
            if (!$isMagentoExtendable && str_starts_with($path, $libraryPath)) {
                // Handle libraries with names like Thirdparty_LibraryName
                if (!str_contains($libraryName, '/') && str_contains($libraryName, '_')) {
                    $pathToUse = $libraryPath;
                    $isMagentoExtendable = true;
                    list($namespace, $module) = explode('_', $libraryName);
                    break;
                }

                // Input libraryName magento-super/framework-explosion-popice
                // Output namespace = MagentoSuper | module = FrameworkExplosionPopice
                list($tmpNamespace, $tmpModule) = explode('/', $libraryName);
                $namespace = '';
                foreach (explode('-', $tmpNamespace) as $value) {
                    $namespace .= ucfirst(strtolower($value));
                }
                $module = '';
                foreach (explode('-', $tmpModule) as $value) {
                    $module .= ucfirst(strtolower($value));
                }
                $pathToUse = $libraryPath;
                $isMagentoExtendable = true;
                break;
            }
        }
        unset($libraryName, $libraryPath);

        try {
            foreach ($this->m2->getListOfThemeDirectories() as $themePath) {
                if ($isMagentoExtendable) {
                    continue;
                }
                if (!str_starts_with($path, $themePath)) {
                    continue;
                }
                $basePath = str_replace($themePath, '', $path);
                if ($basePath === 'etc/view.xml') {
                    return $path; // this is a etc view.xml file within a theme, not necessary to app/code it for prefs
                }

                $parts = explode('/', $basePath);
                if (!str_contains($parts[0], '_')) {
                    continue; // TODO how to handle "web" folder in hyva theme root, anything in there that's necessary?
                }
                $module =  str_replace('_', '/', $parts[0]);
                unset($parts[0]);
                $parts = implode('/', $parts);
                return "app/code/$module/$parts";
            }
            unset($themePath);
        } catch (\Throwable $throwable) {
            if (
                !(
                    str_contains($path, '/Test/') ||
                    str_contains($path, '/tests/')  ||
                    str_contains($path, '/dev/tools/')
                )
            ) {
                throw new \InvalidArgumentException(
                    "Could not work theming for file " . $path,
                    0,
                    $throwable
                );
            }
        }

        if (!$isMagentoExtendable) {
            // Use registered theme roots because the fallback directories omit admin themes.
            if (str_ends_with($path, '/etc/csp_whitelist.xml')) {
                $themeDir = $this->m2->getMagentoRoot() . '/' . dirname($path, 2);
                if (in_array($themeDir, $this->m2->getListOfThemeCodesToPaths(), true)) {
                    return $path;
                }
            }
            return '';
        }

        if (!isset($pathToUse, $namespace, $module)) {
            throw new \InvalidArgumentException("Could not work out namespace/module for magento file");
        }

        $finalPath = str_replace($pathToUse, "app/code/$namespace/$module/", $path);
        return $finalPath;
    }

    /**
     * For a deleted file, walk up from its original directory to the Composer package root.
     * The nearest etc/module.xml supplies the module name. Keep the path relative to that module.
     * Cache each directory lookup, including misses, so other deleted files reuse the result.
     *
     * For magento/module-authorizenet/Model/Directpost.php in the original tree, try Model/etc/module.xml
     * first, then etc/module.xml at the package root. Its Magento_Authorizenet declaration gives us
     * app/code/Magento/Authorizenet/Model/Directpost.php.
     *
     * For example/bundle/src/removed/Model/Target.php, stop at src/removed/etc/module.xml.
     * Its Example_Removed declaration gives us app/code/Example/Removed/Model/Target.php.
     */
    private function getOriginalModulePath(PatchEntry $patchEntry): string
    {
        $path = $patchEntry->getOriginalPath();
        // The two sides share the path within the Composer package, but their roots can differ.
        $parts = explode('/', ltrim($patchEntry->getPath(), './'), 4);
        if (count($parts) !== 4) {
            return '';
        }
        list(, $vendor, $package, $relative) = $parts;
        if (!str_ends_with($path, "/$vendor/$package/$relative")) {
            return '';
        }

        $packageRoot = substr($path, 0, -strlen($relative));
        $root = str_starts_with($path, '/') ? '' : $this->m2->getMagentoRoot() . '/';
        if (!is_file($root . $path)) {
            return '';
        }

        // A Composer package can contain several modules. Only search ancestors inside that package.
        for ($dir = dirname($path); str_starts_with($dir . '/', $packageRoot); $dir = dirname($dir)) {
            if (!array_key_exists($dir, $this->originalModules)) {
                $file = $root . $dir . '/etc/module.xml';
                $this->originalModules[$dir] = is_file($file) ? $this->readModuleName($file) : null;
            }
            $module = $this->originalModules[$dir];
            if ($module === '') {
                return ''; // A malformed declaration must not fall through to a parent module.
            }
            if ($module !== null) {
                return 'app/code/' . str_replace('_', '/', $module) . substr($path, strlen($dir));
            }
        }
        return '';
    }

    /**
     * Read the module declared directly under <config>. Modules in <sequence> are dependencies.
     * For example, this declares Example_Removed and lists Example_Parent as a dependency.
     *
     * <config>
     *     <module name="Example_Removed">
     *         <sequence><module name="Example_Parent"/></sequence>
     *     </module>
     * </config>
     *
     * Return an empty string for an invalid declaration so the lookup stops at this module.
     */
    private function readModuleName(string $file): string
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_file($file, \SimpleXMLElement::class, LIBXML_NONET);
            $name = $xml === false ? '' : (string)($xml->xpath('/config/module/@name')[0] ?? '');
            return preg_match('/^[A-Za-z0-9]+_[A-Za-z0-9]+$/D', $name) ? $name : '';
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
