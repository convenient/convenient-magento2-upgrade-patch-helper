<?php

namespace Ampersand\PatchHelper\Command;

class AnalyseCommandDefinition
{
    private const ANALYSE_COMMAND = 'analyse';
    public const AUDIT_COMMAND = 'audit';
    public const ANALYSE_ALIAS = 'a';
    private const PROJECT_ARGUMENT_NAME = 'project';
    private const PROJECT_ARGUMENT_DESCRIPTION = 'The path to the magento2 project';

    private const VALUE_NONE = 'none';
    private const VALUE_OPTIONAL = 'optional';
    private const VALUE_REQUIRED = 'required';

    private const ANALYSE_OPTIONS = [
        [
            'name' => 'auto-theme-update',
            'command' => self::ANALYSE_COMMAND,
            'shortcut' => 'a',
            'valueMode' => self::VALUE_OPTIONAL,
            'description' => 'Fuzz factor for automatically applying changes to local theme',
        ],
        [
            'name' => 'sort-by-type',
            'shortcut' => null,
            'valueMode' => self::VALUE_NONE,
            'description' => 'Sort the output by override type',
        ],
        [
            'name' => 'phpstorm-threeway-diff-commands',
            'command' => self::ANALYSE_COMMAND,
            'shortcut' => null,
            'valueMode' => self::VALUE_NONE,
            'description' => 'Output phpstorm threeway diff commands',
        ],
        [
            'name' => 'vendor-namespaces',
            'shortcut' => null,
            'valueMode' => self::VALUE_OPTIONAL,
            'description' => 'Only show custom modules with these namespaces (comma separated list)',
        ],
        [
            'name' => 'vendor-namespaces-ignore',
            'shortcut' => null,
            'valueMode' => self::VALUE_REQUIRED,
            'description' => 'Exclude plugin, preference and setup class namespaces (comma separated list)',
        ],
        [
            'name' => 'include-disabled-modules',
            'shortcut' => null,
            'valueMode' => self::VALUE_NONE,
            'description' => 'Include modules explicitly disabled in app/etc/config.php',
        ],
        [
            'name' => 'ignore-info-paths',
            'shortcut' => null,
            'valueMode' => self::VALUE_REQUIRED,
            'description' => 'Exclude INFO rows under these project-relative paths (comma separated list)',
        ],
        [
            'name' => 'filter',
            'shortcut' => null,
            'valueMode' => self::VALUE_REQUIRED,
            'description' => 'Filter the patchfile for entries containing this phrase, used during tool development',
        ],
        [
            'name' => 'pad-table-columns',
            'shortcut' => null,
            'valueMode' => self::VALUE_REQUIRED,
            'description' => 'Pad the table column width',
        ],
        [
            'name' => 'php-strict-errors',
            'shortcut' => null,
            'valueMode' => self::VALUE_NONE,
            'description' => 'Any php errors/warnings/notices will throw an exception',
        ],
        [
            'name' => 'show-info',
            'shortcut' => null,
            'valueMode' => self::VALUE_NONE,
            'description' => 'Show all INFO level reports',
        ],
        [
            'name' => 'show-ignore',
            'shortcut' => null,
            'valueMode' => self::VALUE_NONE,
            'description' => 'Show all IGNORE level reports',
        ],
    ];

    /**
     * @return string
     */
    public static function getAnalyseCommandName()
    {
        return self::ANALYSE_COMMAND;
    }

    /**
     * @return string
     */
    public static function getProjectArgumentName()
    {
        return self::PROJECT_ARGUMENT_NAME;
    }

    /**
     * @return string
     */
    public static function getProjectArgumentDescription()
    {
        return self::PROJECT_ARGUMENT_DESCRIPTION;
    }

    /**
     * @return array<int, array<string, string|null>>
     */
    public static function getAnalyseOptions()
    {
        return self::ANALYSE_OPTIONS;
    }

    /**
     * @param string $valueMode
     * @return bool
     */
    public static function optionAcceptsValue($valueMode)
    {
        return $valueMode === self::VALUE_OPTIONAL || $valueMode === self::VALUE_REQUIRED;
    }

    /**
     * @param string $valueMode
     * @return bool
     */
    public static function optionRequiresValue($valueMode)
    {
        return $valueMode === self::VALUE_REQUIRED;
    }
}
