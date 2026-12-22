<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Assemblies;
use App\Services\Networth;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What the home page shows beside the live market list: the index through
 * the day, each company's 52-week range, the newest forum topics and the
 * richest traders. The same for every visitor, so it is cached briefly.
 */
class HomeController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Cache::remember('home:v1', 20, function () {
            $dayStart = Carbon::parse(Assemblies::today(), Assemblies::timezone())->startOfDay()->toIso8601String();
            $points = DB::select('SELECT at, value FROM index_points WHERE at >= ? ORDER BY at', [$dayStart]);
            // At most ~240 points: one a minute for four hours, thinned beyond that.
            $step = max(1, (int) ceil(count($points) / 240));
            $line = [];
            foreach ($points as $i => $p) {
                if ($i % $step === 0 || $i === count($points) - 1) {
                    $line[] = [$p->at, (int) $p->value];
                }
            }

            $ranges = [];
            foreach (DB::select('SELECT c.symbol, r.low, r.high FROM company_ranges r JOIN companies c ON c.id = r.company_id') as $r) {
                $ranges[$r->symbol] = [(int) $r->low, (int) $r->high];
            }

            $threads = DB::table('forum_threads as t')->join('users as u', 'u.id', '=', 't.user_id')
                ->leftJoin('forum_boards as b', 'b.id', '=', 't.board_id')
                ->whereNull('t.deleted_at')->where(fn ($q) => $q->whereNull('b.staff_only')->orWhere('b.staff_only', false))
                ->orderByDesc('t.last_post_at')->orderByDesc('t.id')->limit(6)
                ->get(['t.id', 't.title', 'u.alias', 't.reply_count', 't.last_post_at', 'b.name as board']);

            // The richest traders by name and what they hold most; no amounts.
            $whales = Cache::remember('home:whales', 300, function () {
                $holdings = Networth::holdings();
                $list = [];
                foreach (array_slice(Networth::now(), 0, 5) as $i => $r) {
                    $list[] = ['rank' => $i + 1, 'alias' => $r->alias, 'top' => $holdings[$r->id] ?? []];
                }

                return $list;
            });

            return ['index_points' => $line, 'ranges' => $ranges, 'threads' => $threads, 'whales' => $whales];
        }));
    }
}
