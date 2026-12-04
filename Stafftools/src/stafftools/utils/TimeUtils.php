<?php

namespace stafftools\utils;

trait TimeUtils {

    /**
     * Parse a duration string like "1d2h30m" into seconds.
     * Returns 0 if no valid units were found.
     */
    protected function parseDuration($input) {
        $seconds = 0;
        if (preg_match_all('/(\d+)([dhms])/', $input, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $value = (int) $match[1];
                switch ($match[2]) {
                    case "d": $seconds += $value * 86400; break;
                    case "h": $seconds += $value * 3600;  break;
                    case "m": $seconds += $value * 60;    break;
                    case "s": $seconds += $value;         break;
                }
            }
        }
        return $seconds;
    }

    /**
     * Format seconds into a human-readable string like "1d 2h 30m 5s".
     */
    protected function formatDuration($seconds) {
        $parts = [];
        if (($d = (int) floor($seconds / 86400)) > 0) $parts[] = "{$d}d";
        if (($h = (int) floor(($seconds % 86400) / 3600)) > 0) $parts[] = "{$h}h";
        if (($m = (int) floor(($seconds % 3600) / 60)) > 0) $parts[] = "{$m}m";
        if (($s = $seconds % 60) > 0) $parts[] = "{$s}s";
        return $parts ? implode(" ", $parts) : "0s";
    }
}
