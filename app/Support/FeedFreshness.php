<?php

namespace App\Support;

/**
 * Reads a supplier feed's own "generated at" time from the start of the file (local file only;
 * the feed URL is never read or logged). Feeds that carry no timestamp report null.
 */
final class FeedFreshness
{
    /** Element names checked, in order. Esquire: <ExportCreated>; Pinnacle: <LastUpdated>. */
    public const TAGS = ['ExportCreated', 'LastUpdated', 'generated', 'Generated', 'created', 'updated', 'date', 'timestamp'];

    /**
     * @return array{at: ?int, age_hours: ?float, tag: ?string}
     */
    public static function inspect(string $path, int $bytes = 65536): array
    {
        $out = ['at' => null, 'age_hours' => null, 'tag' => null];
        $fh = @fopen($path, 'rb');
        if (! $fh) {
            return $out;
        }
        $head = (string) fread($fh, $bytes);
        fclose($fh);
        foreach (self::TAGS as $tag) {
            if (preg_match('/<'.$tag.'>\s*(?:<!\[CDATA\[)?\s*([^<\]]{6,40}?)\s*(?:\]\]>)?\s*<\/'.$tag.'>/', $head, $m)) {
                $ts = strtotime(trim($m[1]));
                if ($ts !== false && $ts > 946684800) { // after 2000-01-01
                    $out['at'] = $ts;
                    $out['age_hours'] = round((time() - $ts) / 3600, 1);
                    $out['tag'] = $tag;

                    return $out;
                }
            }
        }

        return $out;
    }

    /**
     * Null when the feed is acceptable, otherwise the reason to stop.
     * $maxHours <= 0 disables the stop (the age is still reported).
     */
    public static function stopReason(array $info, int $maxHours): ?string
    {
        if ($maxHours <= 0 || $info['age_hours'] === null) {
            return null;
        }
        if ($info['age_hours'] > $maxHours) {
            return sprintf('Feed %s is %.1f h old (max %d h); safety stop, nothing written.', $info['tag'], $info['age_hours'], $maxHours);
        }

        return null;
    }

    public static function note(array $info): string
    {
        return $info['age_hours'] === null ? 'unknown (no timestamp in feed)' : $info['age_hours'].' h ('.$info['tag'].')';
    }
}
