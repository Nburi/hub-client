<?php

namespace NothingToDo\HubClient;

/**
 * Where the family protocol's JSON schemas and example manifests live inside this package, so an app's tests can
 * check its manifest and widget data without a checkout of the hub next to it (docs/protocol in the hub repository
 * is the source; the copies here are kept equal by a test there).
 *
 *     $schemaDir = \NothingToDo\HubClient\Protocol::schemas();   // …/resources/protocol/schemas, e.g. manifest.json, widget-list.json
 *     $examples  = \NothingToDo\HubClient\Protocol::examples();  // …/resources/protocol/examples, e.g. voci.manifest.json
 */
final class Protocol
{
    /** The directory with manifest.json, widget-*.json, event.json, shape-*.json … */
    public static function schemas(): string
    {
        return dirname(__DIR__).'/resources/protocol/schemas';
    }

    /** The directory with the example manifest of every family app and example widget data. */
    public static function examples(): string
    {
        return dirname(__DIR__).'/resources/protocol/examples';
    }
}
