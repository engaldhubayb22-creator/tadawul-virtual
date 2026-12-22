<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Sector of each listed company. The list comes from the old site's company
 * table (the 2013 market sectors) and, for companies listed later, from the
 * range their symbol falls in. Normally only companies without a sector are
 * touched, so whatever the admin sets by hand stays; $all moves every listed
 * company to this one naming, which is done once when the list is adopted.
 */
class Sectors
{
    /** @return int companies given a sector */
    public static function fill(?string $file = null, bool $all = false): int
    {
        $map = json_decode(file_get_contents($file ?? database_path('history/saudi-sectors.json')), true) ?: [];
        if (! $map) {
            return 0;
        }
        // A sector is created only when a company needs it.
        $ids = DB::table('sectors')->pluck('id', 'name')->all();
        $filled = 0;
        $companies = DB::table('companies')->when(! $all, fn ($q) => $q->whereNull('sector_id'))->pluck('sector_id', 'symbol');
        foreach ($companies as $symbol => $current) {
            $name = $map[$symbol] ?? null;
            if ($name === null) {
                continue;
            }
            if (! isset($ids[$name])) {
                DB::table('sectors')->insertOrIgnore(['name' => $name]);
                $ids[$name] = DB::table('sectors')->where('name', $name)->value('id');
            }
            if ($current !== $ids[$name]) {
                $filled += DB::table('companies')->where('symbol', $symbol)->update(['sector_id' => $ids[$name]]);
            }
        }

        return $filled;
    }
}
