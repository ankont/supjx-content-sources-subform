<?php
namespace SuperSoft\Plugin\Content\Sources\Support;

use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Registry\Registry;

/** Narrow opt-in boundary: other Joomla fields and content plugins still run normally. */
final class SourceFieldData
{
    private static int $dataOnly = 0;
    private static array $active = [];

    public static function withoutRendering(callable $consumer)
    {
        self::$dataOnly++;
        try { return $consumer(); } finally { self::$dataOnly--; }
    }

    public static function withRendering(callable $consumer)
    {
        $previous = self::$dataOnly; self::$dataOnly = 0;
        try { return $consumer(); } finally { self::$dataOnly = $previous; }
    }

    public static function maxDepth(?int $contentsLevels = null): int
    {
        if ($contentsLevels === null && class_exists(PluginHelper::class)) {
            $plugin = PluginHelper::getPlugin('content', 'sources');
            if ($plugin && isset($plugin->params)) {
                $params = $plugin->params instanceof Registry ? $plugin->params : new Registry($plugin->params);
                $contentsLevels = (int) $params->get('contents_levels', 3);
            }
        }
        return max(1, $contentsLevels ?? 3) + 2;
    }

    public static function configuration(object $field): ?array
    {
        if (($field->type ?? 'sources') !== 'sources') { return null; }
        $raw = $field->rawvalue ?? $field->value ?? '';
        if (!is_string($raw) || trim($raw) === '') { return null; }
        try { return InlineConfig::decode($raw); } catch (\Throwable $error) { return null; }
    }

    public static function render(object $item, object $field, callable $render, ?int $contentsLevels = null): string
    {
        if (self::$dataOnly || count(self::$active) >= self::maxDepth($contentsLevels)) { return ''; }
        $key = hash('sha256', serialize([$item->id ?? 0, $field->id ?? $field->name ?? '',
            $field->rawvalue ?? $field->value ?? '']));
        if (isset(self::$active[$key])) { return ''; }
        self::$active[$key] = true;
        try { return (string) $render(); } finally { unset(self::$active[$key]); }
    }
}
