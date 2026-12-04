<?php
/**
 * Cost math for the estimator. Pure functions: no file, network, or clock access.
 * All money math for the plugin lives here; pages only display the results.
 *
 * A "share" is one entry of the scanner's JSON (see scripts/scan.sh).
 * A "pricing table" maps a storage class name to its rates (see default-pricing.cfg).
 */
final class UcbEstimate
{
    public const GIB = 1073741824;

    /** Storage class used by each tier. Tier "skip" uploads nothing. */
    public const TIER_CLASS = ['archive' => 'ARCHIVE', 'rolling' => 'NEARLINE'];

    public const TIERS = ['archive', 'rolling', 'skip'];

    /** Share-name patterns (lower case) that suggest transient data. */
    public const TRANSIENT_NAMES = ['taildrop', 'frigate*', 'downloads', 'tmp', 'temp', 'cache'];

    /** Above this fraction of bytes changed in 30 days, Archive is a poor fit. */
    public const CHURN_THRESHOLD = 0.05;

    public const MANY_SMALL_FILES = 100000;

    public static function gib(int|float $bytes): float
    {
        return $bytes / self::GIB;
    }

    /** Fraction of the share's bytes whose files changed in the last 30 days. */
    public static function churn(array $share): float
    {
        $bytes = (float)($share['bytes'] ?? 0);
        if ($bytes <= 0) {
            return 0.0;
        }
        return (float)($share['changed_30d_bytes'] ?? 0) / $bytes;
    }

    /**
     * Suggest a tier for a share.
     *
     * @return array{tier:string, reason:string, warnings:list<string>}
     */
    public static function suggestTier(array $share): array
    {
        $name = strtolower((string)($share['name'] ?? ''));
        $churn = self::churn($share);
        $warnings = [];

        if ((int)($share['files'] ?? 0) === 0) {
            return ['tier' => 'skip', 'reason' => 'empty share', 'warnings' => []];
        }
        foreach (self::TRANSIENT_NAMES as $pattern) {
            if (fnmatch($pattern, $name)) {
                return ['tier' => 'skip', 'reason' => 'name suggests temporary data', 'warnings' => []];
            }
        }
        if (str_contains($name, 'backup')) {
            return ['tier' => 'rolling', 'reason' => 'name suggests rotating backups', 'warnings' => []];
        }
        if ($churn > self::CHURN_THRESHOLD) {
            $warnings[] = sprintf(
                '%.0f%% of this share changed in the last 30 days. In Archive, every overwritten file is billed for a full year.',
                $churn * 100
            );
            return ['tier' => 'rolling', 'reason' => 'changes often', 'warnings' => $warnings];
        }
        if ((int)($share['small_files'] ?? 0) > self::MANY_SMALL_FILES) {
            $warnings[] = 'Many small files: consider a one-time tarball of finished subfolders to cut upload fees.';
        }
        return ['tier' => 'archive', 'reason' => 'stable data', 'warnings' => $warnings];
    }

    /**
     * Cost of holding $bytes in $files objects at the given rates.
     *
     * @return array{monthly:float, upload_ops:float, restore:float}
     */
    public static function classCosts(int|float $bytes, int|float $files, array $rate): array
    {
        $gib = self::gib($bytes);
        return [
            'monthly' => $gib * (float)$rate['storage_gib_month'],
            'upload_ops' => $files / 1000 * (float)$rate['class_a_per_1k'],
            'restore' => $gib * ((float)$rate['retrieval_gib'] + (float)$rate['egress_gib']),
        ];
    }

    /**
     * Bytes and files that a tier keeps in the cloud for this share.
     * Rolling keeps only what falls inside the bucket's lifecycle window.
     *
     * @return array{bytes:float, files:float}
     */
    public static function footprint(array $share, string $tier): array
    {
        if ($tier === 'skip') {
            return ['bytes' => 0.0, 'files' => 0.0];
        }
        if ($tier === 'rolling' && isset($share['rolling_window_bytes'])) {
            return [
                'bytes' => (float)$share['rolling_window_bytes'],
                'files' => (float)($share['rolling_window_files'] ?? 0),
            ];
        }
        return ['bytes' => (float)($share['bytes'] ?? 0), 'files' => (float)($share['files'] ?? 0)];
    }

    /**
     * Cost of one share in one tier.
     *
     * @return array{monthly:float, upload_ops:float, restore:float, bytes:float, files:float}
     */
    public static function shareCosts(array $share, string $tier, array $pricing): array
    {
        $fp = self::footprint($share, $tier);
        if ($tier === 'skip') {
            return ['monthly' => 0.0, 'upload_ops' => 0.0, 'restore' => 0.0] + $fp;
        }
        if (!isset(self::TIER_CLASS[$tier])) {
            throw new InvalidArgumentException("unknown tier: $tier");
        }
        $class = self::TIER_CLASS[$tier];
        if (!isset($pricing[$class])) {
            throw new InvalidArgumentException("no pricing for storage class: $class");
        }
        return self::classCosts($fp['bytes'], $fp['files'], $pricing[$class]) + $fp;
    }

    /**
     * Build the estimate table.
     *
     * @param array $scan    decoded scanner JSON
     * @param array $tierMap share name => chosen tier; shares not listed use the suggestion
     * @param array $pricing pricing table
     * @return array{rows:list<array>, totals:array, classes:list<string>}
     */
    public static function estimate(array $scan, array $tierMap, array $pricing): array
    {
        $classes = array_keys($pricing);
        $zero = ['monthly' => 0.0, 'upload_ops' => 0.0, 'restore' => 0.0];
        $totals = ['bytes' => 0.0, 'files' => 0.0, 'cloud_bytes' => 0.0, 'what_if' => []] + $zero;
        foreach ($classes as $class) {
            $totals['what_if'][$class] = $zero;
        }

        $rows = [];
        foreach (($scan['shares'] ?? []) as $share) {
            $suggestion = self::suggestTier($share);
            $name = (string)$share['name'];
            $tier = $tierMap[$name] ?? $suggestion['tier'];
            if (!in_array($tier, self::TIERS, true)) {
                throw new InvalidArgumentException("unknown tier for share $name: $tier");
            }
            $costs = self::shareCosts($share, $tier, $pricing);

            $whatIf = [];
            foreach ($classes as $class) {
                $whatIf[$class] = self::classCosts((float)$share['bytes'], (float)$share['files'], $pricing[$class]);
            }

            $rows[] = [
                'name' => $name,
                'bytes' => (float)$share['bytes'],
                'files' => (int)$share['files'],
                'small_files' => (int)($share['small_files'] ?? 0),
                'changed_30d_bytes' => (float)($share['changed_30d_bytes'] ?? 0),
                'churn' => self::churn($share),
                'suggested' => $suggestion['tier'],
                'reason' => $suggestion['reason'],
                'warnings' => $suggestion['warnings'],
                'tier' => $tier,
                'costs' => $costs,
                'what_if' => $whatIf,
            ];

            if ($tier === 'skip') {
                continue;
            }
            $totals['bytes'] += (float)$share['bytes'];
            $totals['files'] += (float)$share['files'];
            $totals['cloud_bytes'] += $costs['bytes'];
            foreach (array_keys($zero) as $k) {
                $totals[$k] += $costs[$k];
                foreach ($classes as $class) {
                    $totals['what_if'][$class][$k] += $whatIf[$class][$k];
                }
            }
        }
        return ['rows' => $rows, 'totals' => $totals, 'classes' => $classes];
    }
}
