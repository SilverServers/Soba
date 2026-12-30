<?php

declare(strict_types=1);

namespace Cms\Commerce;

/**
 * MONEY SPLIT OVER LINES, TO THE CENT.
 *
 * A discount over the goods it came off, a refund over the goods it was for.
 * The shares always add up to exactly what was split: each line's is the
 * whole split as far as that line, less the split before it, so a cent lands
 * where the running sum rounds and none is made or lost. Migration 187 splits
 * the discounts of orders already placed the same way.
 */
final class Shares
{
    /**
     * `$total` split in proportion to `$weights`, by their keys.
     *
     * @param  array<int|string, int> $weights none below 0
     * @return array<int|string, int>
     */
    public static function of(int $total, array $weights): array
    {
        $whole = (int) array_sum($weights);
        $out   = [];
        $upto  = 0;
        $given = 0;
        foreach ($weights as $key => $weight) {
            $upto     += $weight;
            $so        = $whole > 0 ? intdiv($total * $upto * 2 + $whole, $whole * 2) : 0;
            $out[$key] = $so - $given;
            $given     = $so;
        }

        return $out;
    }

    /**
     * The same, with no share past the room its line has: what does not fit
     * goes to the other lines by their weights, then to any line by the room
     * it has left, and what fits nowhere is left out.
     *
     * @param  array<int, int> $weights
     * @param  array<int, int> $room
     * @return array<int, int> by the keys of `$room`
     */
    public static function within(int $total, array $weights, array $room): array
    {
        $out  = array_fill_keys(array_keys($room), 0);
        $left = min($total, (int) array_sum($room));
        while ($left > 0) {
            $free = array_filter(array_map(static fn (int $id): int => $room[$id] - $out[$id], array_combine(array_keys($room), array_keys($room))));
            $open = array_filter(array_intersect_key($weights, $free));
            foreach (self::of($left, $open !== [] ? $open : $free) as $id => $share) {
                $share    = min($share, $free[$id]);
                $out[$id] += $share;
                $left     -= $share;
            }
        }

        return $out;
    }
}
