<?php
/**
 * Reads the plugin's configuration files. Paths can be overridden for tests.
 */
final class UcbConfig
{
    public const PLUGIN = 'unraid-cloud-backup-plugin';

    private const RATE_KEYS = ['storage_gib_month', 'min_days', 'class_a_per_1k', 'retrieval_gib', 'egress_gib'];

    public static function pluginDir(): string
    {
        return getenv('CB_PLUGIN_DIR') ?: dirname(__DIR__);
    }

    public static function configDir(): string
    {
        return getenv('CB_CONFIG_DIR') ?: '/boot/config/plugins/' . self::PLUGIN;
    }

    /**
     * Pricing table: the shipped defaults with the user's pricing.cfg laid over them,
     * section by section. Rates are returned as floats.
     */
    public static function pricing(?string $defaultFile = null, ?string $userFile = null): array
    {
        $defaultFile ??= self::pluginDir() . '/default-pricing.cfg';
        $userFile ??= self::configDir() . '/pricing.cfg';

        $table = self::readIni($defaultFile);
        if ($table === []) {
            throw new RuntimeException("cannot read pricing table: $defaultFile");
        }
        foreach (self::readIni($userFile) as $class => $values) {
            if (is_array($values)) {
                $table[$class] = $values + ($table[$class] ?? []);
            }
        }

        foreach ($table as $class => $values) {
            foreach (self::RATE_KEYS as $key) {
                $raw = $values[$key] ?? 0;
                if (!is_numeric($raw) || (float)$raw < 0) {
                    throw new RuntimeException("pricing [$class] $key must be a number of zero or more");
                }
                $table[$class][$key] = (float)$raw;
            }
            $table[$class]['label'] = (string)($values['label'] ?? $class);
        }
        return $table;
    }

    private static function readIni(string $file): array
    {
        if (!is_readable($file)) {
            return [];
        }
        $data = parse_ini_file($file, true, INI_SCANNER_RAW);
        return is_array($data) ? $data : [];
    }
}
