<?php

namespace Ampersand\PatchHelper;

class Checks
{
    public const TYPE_REDUNDANT_OVERRIDE = 'Redundant Override';
    public const TYPE_FILE_OVERRIDE = 'Override (phtml/js/html)';
    public const TYPE_OVERRIDE_TARGET_REMOVED = 'Override target removed';
    public const TYPE_QUEUE_CONSUMER_ADDED = 'Queue consumer added';
    public const TYPE_QUEUE_CONSUMER_REMOVED = 'Queue consumer removed';
    public const TYPE_QUEUE_CONSUMER_CHANGED = 'Queue consumer changed';
    public const TYPE_INDEXER_ADDED = 'Indexer added';
    public const TYPE_INDEXER_REMOVED = 'Indexer removed';
    public const TYPE_INDEXER_CHANGED = 'Indexer changed';
    public const TYPE_SYSTEM_CONFIG_ADDED = 'System config added';
    public const TYPE_SYSTEM_CONFIG_REMOVED = 'System config removed';
    public const TYPE_SYSTEM_CONFIG_CHANGED = 'System config changed';
    public const TYPE_CSP_ADDED = 'CSP added';
    public const TYPE_CSP_REMOVED = 'CSP removed';
    public const TYPE_CSP_CHANGED = 'CSP changed';
    public const TYPE_WEBAPI_REST_ADDED = 'REST WebAPI added';
    public const TYPE_WEBAPI_REST_REMOVED = 'REST WebAPI removed';
    public const TYPE_WEBAPI_REST_CHANGED = 'REST WebAPI changed';
    public const TYPE_WEBAPI_REST_TARGET_CHANGED = 'REST WebAPI target changed';
    public const TYPE_GRAPHQL_QUERY_ADDED = 'GraphQL Query added';
    public const TYPE_GRAPHQL_QUERY_REMOVED = 'GraphQL Query removed';
    public const TYPE_GRAPHQL_QUERY_CHANGED = 'GraphQL Query changed';
    public const TYPE_GRAPHQL_MUTATION_ADDED = 'GraphQL Mutation added';
    public const TYPE_GRAPHQL_MUTATION_REMOVED = 'GraphQL Mutation removed';
    public const TYPE_GRAPHQL_MUTATION_CHANGED = 'GraphQL Mutation changed';
    public const TYPE_GRAPHQL_TYPE_FIELD_ADDED = 'GraphQL Type Field added';
    public const TYPE_GRAPHQL_TYPE_FIELD_REMOVED = 'GraphQL Type Field removed';
    public const TYPE_GRAPHQL_TYPE_FIELD_CHANGED = 'GraphQL Type Field changed';
    public const TYPE_GRAPHQL_TYPE_FIELD_TARGET_CHANGED = 'GraphQL Type Field target changed';
    public const TYPE_GRAPHQL_QUERY_TARGET_CHANGED = 'GraphQL Query target changed';
    public const TYPE_GRAPHQL_MUTATION_TARGET_CHANGED = 'GraphQL Mutation target changed';
    public const TYPE_PREFERENCE_REMOVED = 'Preference Removed';
    public const TYPE_PREFERENCE = 'Preference';
    public const TYPE_METHOD_PLUGIN = 'Plugin';
    public const TYPE_METHOD_PLUGIN_DISABLED = 'Plugin Disabled';
    public const TYPE_METHOD_PLUGIN_ENABLED = 'Plugin Enabled';
    public const TYPE_DB_SCHEMA_ADDED = 'DB schema added';
    public const TYPE_DB_SCHEMA_CHANGED = 'DB schema changed';
    public const TYPE_DB_SCHEMA_REMOVED = 'DB schema removed';
    public const TYPE_DB_SCHEMA_TARGET_CHANGED = 'DB schema target changed';
    public const TYPE_SETUP_PATCH_DATA = 'Setup Patch Data';
    public const TYPE_SETUP_PATCH_SCHEMA = 'Setup Patch Schema';
    public const TYPE_SETUP_SCRIPT = 'Setup Script';
    public const TYPE_HYVA_CMS_ADDED = 'Hyva CMS added';
    public const TYPE_HYVA_CMS_REMOVED = 'Hyva CMS removed';
    public const TYPE_HYVA_CMS_CHANGED = 'Hyva CMS changed';
    public const TYPE_HYVA_CMS_INCLUDE_ADDED = 'Hyva CMS Include added';
    public const TYPE_HYVA_CMS_INCLUDE_REMOVED = 'Hyva CMS Include removed';
    public const TYPE_HYVA_CMS_INCLUDE_CHANGED = 'Hyva CMS Include changed';

    /**
     * @var string[]
     */
    public static $dbSchemaTypes = [
        self::TYPE_DB_SCHEMA_ADDED,
        self::TYPE_DB_SCHEMA_CHANGED,
        self::TYPE_DB_SCHEMA_REMOVED,
        self::TYPE_DB_SCHEMA_TARGET_CHANGED
    ];

    /**
     * @var string[]
     */
    public static $webApiRestTypes = [
        self::TYPE_WEBAPI_REST_ADDED,
        self::TYPE_WEBAPI_REST_CHANGED,
        self::TYPE_WEBAPI_REST_REMOVED
    ];

    /**
     * @var string[]
     */
    public static $graphQlTypes = [
        self::TYPE_GRAPHQL_QUERY_ADDED,
        self::TYPE_GRAPHQL_QUERY_CHANGED,
        self::TYPE_GRAPHQL_QUERY_REMOVED,
        self::TYPE_GRAPHQL_MUTATION_ADDED,
        self::TYPE_GRAPHQL_MUTATION_CHANGED,
        self::TYPE_GRAPHQL_MUTATION_REMOVED,
        self::TYPE_GRAPHQL_TYPE_FIELD_ADDED,
        self::TYPE_GRAPHQL_TYPE_FIELD_CHANGED,
        self::TYPE_GRAPHQL_TYPE_FIELD_REMOVED
    ];

    /**
     * @var string[]
     */
    public static $excludeFromThreeWayDiff = [
        self::TYPE_DB_SCHEMA_ADDED,
        self::TYPE_DB_SCHEMA_CHANGED,
        self::TYPE_DB_SCHEMA_REMOVED,
        self::TYPE_DB_SCHEMA_TARGET_CHANGED,
        self::TYPE_SYSTEM_CONFIG_ADDED,
        self::TYPE_SYSTEM_CONFIG_REMOVED,
        self::TYPE_SYSTEM_CONFIG_CHANGED,
        self::TYPE_CSP_ADDED,
        self::TYPE_CSP_REMOVED,
        self::TYPE_CSP_CHANGED,
        self::TYPE_SETUP_PATCH_DATA,
        self::TYPE_SETUP_PATCH_SCHEMA,
        self::TYPE_SETUP_SCRIPT,
        self::TYPE_METHOD_PLUGIN,
        self::TYPE_METHOD_PLUGIN_DISABLED,
        self::TYPE_METHOD_PLUGIN_ENABLED,
        self::TYPE_HYVA_CMS_ADDED,
        self::TYPE_HYVA_CMS_REMOVED,
        self::TYPE_HYVA_CMS_CHANGED,
        self::TYPE_HYVA_CMS_INCLUDE_ADDED,
        self::TYPE_HYVA_CMS_INCLUDE_REMOVED,
        self::TYPE_HYVA_CMS_INCLUDE_CHANGED,
    ];
}
