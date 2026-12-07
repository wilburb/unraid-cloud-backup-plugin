<?php
/**
 * Cost math for the estimator. Pure functions: no file, network, or clock access.
 * All money math for the plugin lives here; pages only display the results.
 *
 * A "share" is one entry of the scanner's JSON (see scripts/scan.sh).
 * A "pricing table" maps a storage class name to its rates (see default-pricing.cfg).
 * A "plan" says where and how a share is uploaded (see UcbConfig::normalizePlan).
 */
final class UcbEstimate
{
    public const GIB = 1073741824;

    public const MODES = ['copy', 'rolling', 'packed'];

    /** Days between runs for the named schedules. */
    public const SCHEDULE_DAYS = ['daily' => 1, 'weekly' => 7, 'monthly' => 30];

    /** Share-name patterns (lower case) that suggest temporary data. */
    public const TRANSIENT_NAMES = ['downloads', 'tmp', 'temp', 'cache', 'incoming', 'transcode'];

    /** Above this fraction of bytes changed in 30 days, add-only storage is a poor fit. */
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
     * Suggest what kind of plan suits a share: 'archive' (stable data, add-only),
     * 'rolling' (changes often), or 'skip'.
     *
     * @return array{kind:string, reason:string, warnings:list<string>}
     */
    public static function suggest(array $share): array
    {
        $name = strtolower((string)($share['name'] ?? ''));
        $churn = self::churn($share);
        $warnings = [];

        if ((int)($share['files'] ?? 0) === 0) {
            return ['kind' => 'skip', 'reason' => 'empty share', 'warnings' => []];
        }
        foreach (self::TRANSIENT_NAMES as $pattern) {
            if (fnmatch($pattern, $name)) {
                return ['kind' => 'skip', 'reason' => 'name suggests temporary data', 'warnings' => []];
            }
        }
        if (str_contains($name, 'backup')) {
            return ['kind' => 'rolling', 'reason' => 'name suggests rotating backups', 'warnings' => []];
        }
        if ($churn > self::CHURN_THRESHOLD) {
            $warnings[] = sprintf(
                '%.0f%% of this share changed in the last 30 days. In an archive class, every overwritten file is billed for the full minimum duration.',
                $churn * 100
            );
            return ['kind' => 'rolling', 'reason' => 'changes often', 'warnings' => $warnings];
        }
        if ((int)($share['small_files'] ?? 0) > self::MANY_SMALL_FILES) {
            $warnings[] = 'Many small files: upload fees are per file. A packed plan, or a one-time tarball of finished subfolders, would cut them.';
        }
        return ['kind' => 'archive', 'reason' => 'stable data', 'warnings' => $warnings];
    }

    /**
     * Pick the plan id that matches a suggestion: the first 'copy' plan for
     * stable data, the first 'rolling' plan for changing data. '' means skip.
     */
    public static function suggestPlan(array $share, array $plans): string
    {
        $kind = self::suggest($share)['kind'];
        $mode = ['archive' => 'copy', 'rolling' => 'rolling'][$kind] ?? null;
        if ($mode === null) {
            return '';
        }
        foreach ($plans as $id => $plan) {
            if (($plan['mode'] ?? '') === $mode) {
                return (string)$id;
            }
        }
        return '';
    }

    /** Days between runs of a plan. Custom schedules are assumed monthly. */
    public static function intervalDays(array $plan): int
    {
        return self::SCHEDULE_DAYS[$plan['schedule'] ?? ''] ?? 30;
    }

    /**
     * How many complete copies a packed plan holds in the cloud once it has
     * been running for a while. With no retention, this is one year's worth.
     */
    public static function packedCopies(array $plan): int
    {
        $interval = self::intervalDays($plan);
        $retention = (int)($plan['retention_days'] ?? 0);
        $days = $retention > 0 ? $retention : 365;
        return max(1, (int)ceil($days / $interval));
    }

    /**
     * What a plan keeps in the cloud for this share.
     *
     * @return array{bytes:float, files:float, copies:int}
     */
    public static function footprint(array $share, array $plan): array
    {
        $bytes = (float)($share['bytes'] ?? 0);
        $files = (float)($share['files'] ?? 0);
        switch ($plan['mode'] ?? '') {
            case 'copy':
                return ['bytes' => $bytes, 'files' => $files, 'copies' => 1];
            case 'rolling':
                if (isset($share['rolling_window_bytes'])) {
                    return [
                        'bytes' => (float)$share['rolling_window_bytes'],
                        'files' => (float)($share['rolling_window_files'] ?? 0),
                        'copies' => 1,
                    ];
                }
                return ['bytes' => $bytes, 'files' => $files, 'copies' => 1];
            case 'packed':
                $copies = self::packedCopies($plan);
                return ['bytes' => $bytes * $copies, 'files' => (float)$copies, 'copies' => $copies];
        }
        throw new InvalidArgumentException('unknown plan mode: ' . ($plan['mode'] ?? ''));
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
     * Cost of copying one stored object inside the cloud (restoring an old
     * version as a new file): the retrieval fee and one write operation now,
     * plus what the copy adds to the monthly bill.
     *
     * @return array{fee: float, monthly: float, min_days: int}
     */
    public static function versionCopyCosts(int|float $bytes, array $rate): array
    {
        return [
            'fee' => self::gib($bytes) * (float)$rate['retrieval_gib'] + (float)$rate['class_a_per_1k'] / 1000,
            'monthly' => self::gib($bytes) * (float)$rate['storage_gib_month'],
            'min_days' => (int)$rate['min_days'],
        ];
    }

    /** How many object names the provider returns per list request. */
    public const LIST_PAGE = 1000;

    /**
     * Cost of listing the names of $objects stored objects (a whole remote,
     * for search): one list request per LIST_PAGE names, at least one.
     *
     * @return array{requests: int, fee: float}
     */
    public static function listCosts(int|float $objects, array $rate): array
    {
        $requests = max(1, (int)ceil(max(0, $objects) / self::LIST_PAGE));
        return ['requests' => $requests, 'fee' => $requests / 1000 * (float)$rate['class_a_per_1k']];
    }

    /**
     * Cost of what one run uploaded (or would upload): the storage it adds per
     * month and the one-time fee for the upload operations.
     *
     * @return array{monthly: float, upload_ops: float}
     */
    public static function uploadCosts(int|float $bytes, int|float $files, array $rate): array
    {
        $costs = self::classCosts($bytes, $files, $rate);
        return ['monthly' => $costs['monthly'], 'upload_ops' => $costs['upload_ops']];
    }

    /**
     * Cost of one share under one plan.
     *   monthly     steady-state storage cost
     *   upload_ops  operation fees for the first upload
     *   restore     retrieval + egress to bring one complete copy back
     *
     * @return array{monthly:float, upload_ops:float, restore:float, bytes:float, files:float, copies:int}
     */
    public static function planCosts(array $share, array $plan, array $pricing): array
    {
        $class = (string)($plan['class'] ?? '');
        if (!isset($pricing[$class])) {
            throw new InvalidArgumentException("no pricing for storage class: $class");
        }
        $fp = self::footprint($share, $plan);
        $costs = self::classCosts($fp['bytes'], $fp['files'], $pricing[$class]);
        if ($fp['copies'] > 1) {
            // A restore fetches one copy, and the first run uploads one object.
            $costs['restore'] /= $fp['copies'];
            $costs['upload_ops'] /= $fp['copies'];
        }
        return $costs + $fp;
    }

    /**
     * Build the estimate table.
     *
     * @param array $scan        decoded scanner JSON
     * @param array $assignments share name => ['plan' => plan id or '' for skip]; shares
     *                           not listed use the suggestion
     * @param array $plans       plan id => plan
     * @param array $pricing     pricing table
     * @return array{rows:list<array>, totals:array, classes:list<string>}
     */
    public static function estimate(array $scan, array $assignments, array $plans, array $pricing): array
    {
        $classes = array_keys($pricing);
        $zero = ['monthly' => 0.0, 'upload_ops' => 0.0, 'restore' => 0.0];
        $skip = $zero + ['bytes' => 0.0, 'files' => 0.0, 'copies' => 0];
        $totals = ['bytes' => 0.0, 'files' => 0.0, 'cloud_bytes' => 0.0, 'what_if' => []] + $zero;
        foreach ($classes as $class) {
            $totals['what_if'][$class] = $zero;
        }

        $rows = [];
        foreach (($scan['shares'] ?? []) as $share) {
            $name = (string)$share['name'];
            $suggestion = self::suggest($share);
            $suggestedPlan = self::suggestPlan($share, $plans);
            $warnings = $suggestion['warnings'];

            if (isset($assignments[$name]) && array_key_exists('plan', $assignments[$name])) {
                $planId = (string)$assignments[$name]['plan'];
                $assigned = true;
                if ($planId !== '' && !isset($plans[$planId])) {
                    $warnings[] = "Assigned plan \"$planId\" no longer exists; this share is not being backed up.";
                    $planId = '';
                }
            } else {
                $planId = $suggestedPlan;
                $assigned = false;
            }

            $planCosts = [];
            foreach ($plans as $id => $plan) {
                $planCosts[$id] = self::planCosts($share, $plan, $pricing);
            }
            $costs = $planId === '' ? $skip : $planCosts[$planId];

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
                'suggested_kind' => $suggestion['kind'],
                'suggested_plan' => $suggestedPlan,
                'reason' => $suggestion['reason'],
                'warnings' => $warnings,
                'plan' => $planId,
                'assigned' => $assigned,
                'costs' => $costs,
                'plan_costs' => $planCosts,
                'what_if' => $whatIf,
            ];

            if ($planId === '') {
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
