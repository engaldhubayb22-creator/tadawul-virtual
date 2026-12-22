<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Assemblies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * General assemblies: the public list with results, a member's vote, and the
 * board's side (the admin calls an assembly or declares an interim dividend).
 */
class AssemblyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = auth('sanctum')->user();
        $rows = DB::table('assemblies as a')->join('companies as c', 'c.id', '=', 'a.company_id')
            ->orderByRaw("CASE a.status WHEN 'voting' THEN 0 WHEN 'approved' THEN 1 WHEN 'entitled' THEN 1 ELSE 2 END")
            ->orderByDesc('a.id')->limit(60)->get(['a.*', 'c.symbol', 'c.name']);
        $mine = $user === null ? [] : DB::table('assembly_votes')->where('user_id', $user->id)
            ->whereIn('assembly_id', $rows->pluck('id'))->pluck('choice', 'assembly_id')->all();
        $held = $user === null ? [] : DB::table('positions')->where('user_id', $user->id)
            ->whereIn('company_id', $rows->pluck('company_id')->unique())->pluck('qty', 'company_id')->all();
        $due = $user === null ? [] : DB::table('assembly_entitlements')->where('user_id', $user->id)
            ->whereIn('assembly_id', $rows->pluck('id'))->get()->keyBy('assembly_id')->all();

        return response()->json(['assemblies' => $rows->map(function ($a) use ($mine, $held, $due) {
            $open = $a->status === 'voting';
            $seen = $open ? Assemblies::attendance($a) : ['base' => (int) $a->base_shares,
                'present' => (int) $a->yes_shares + (int) $a->no_shares + (int) $a->abstain_shares, 'quorum_bps' => null];
            $d = $due[$a->id] ?? null;

            return [
                'id' => $a->id, 'symbol' => $a->symbol, 'name' => $a->name, 'kind' => $a->kind, 'status' => $a->status,
                'what' => Assemblies::describe($a), 'cash_per_share' => (int) $a->cash_per_share,
                'bonus_num' => (int) $a->bonus_num, 'bonus_den' => (int) $a->bonus_den,
                'meeting_at' => $a->meeting_at, 'round' => (int) $a->round, 'pay_on' => $a->pay_on, 'eligible_on' => $a->eligible_on,
                'base' => $seen['base'], 'present' => $seen['present'], 'quorum_bps' => $seen['quorum_bps'],
                // Votes are shown once counted, never while voting is open.
                'yes' => $open ? null : $a->yes_shares, 'no' => $open ? null : $a->no_shares, 'abstain' => $open ? null : $a->abstain_shares,
                'cash_total' => (int) $a->cash_total, 'bonus_total' => (int) $a->bonus_total,
                'old_price' => $a->old_price, 'new_price' => $a->new_price,
                'my_vote' => $mine[$a->id] ?? null, 'my_shares' => (int) ($held[$a->company_id] ?? 0),
                'my_due' => $d === null ? null : ['qty' => (int) $d->qty, 'cash' => (int) $d->cash, 'bonus' => (int) $d->bonus,
                    'fraction_cash' => (int) $d->fraction_cash, 'paid' => $d->paid_at !== null],
            ];
        })]);
    }

    public function vote(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['choice' => ['required', Rule::in(['yes', 'no', 'abstain'])]]);
        $error = Assemblies::vote($id, $request->user()->id, $data['choice']);

        return $error === null ? response()->json(['status' => 'ok']) : response()->json(['message' => $error], 422);
    }

    /** The board's recommendation, or with "direct" an interim dividend paid without a vote. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'symbol' => ['required', 'string', Rule::exists('companies', 'symbol')],
            'cash_per_share' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'bonus_num' => ['nullable', 'integer', 'min:0', 'max:20'],
            'bonus_den' => ['required_with:bonus_num', 'nullable', 'integer', 'min:1', 'max:100'],
            'period' => ['nullable', 'string', 'max:80'],
            'direct' => ['nullable', 'boolean'],
            'meeting_at' => ['required_unless:direct,true', 'nullable', 'date'],
            'pay_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $cash = (int) ($data['cash_per_share'] ?? 0);
        $bonus = (int) ($data['bonus_num'] ?? 0);
        $direct = (bool) ($data['direct'] ?? false);
        if ($cash === 0 && $bonus === 0) {
            return response()->json(['message' => 'حدد توزيعًا نقديًا أو أسهم منحة'], 422);
        }
        if ($direct && $bonus > 0) {
            return response()->json(['message' => 'أسهم المنحة زيادة في رأس المال ولا تُقر إلا من الجمعية العامة غير العادية'], 422);
        }
        $meeting = $direct ? now() : Carbon::parse($data['meeting_at']);
        if (! $direct && $meeting->lt(now()->addMinutes(5))) {
            return response()->json(['message' => 'موعد الاجتماع يجب أن يكون بعد خمس دقائق من الآن على الأقل'], 422);
        }
        $day = Carbon::parse($meeting->copy()->setTimezone(Assemblies::timezone())->toDateString());
        if ($cash > 0 && isset($data['pay_on'])) {
            $pay = Carbon::parse($data['pay_on']);
            if ($pay->lte($day) || $pay->gt($day->copy()->addDays(Assemblies::PAY_WITHIN_DAYS))) {
                return response()->json(['message' => 'تاريخ التوزيع يكون بعد يوم الأحقية وخلال '.Assemblies::PAY_WITHIN_DAYS.' يومًا منه'], 422);
            }
        }
        $company = DB::table('companies')->where('symbol', $data['symbol'])->first();
        if ($company->status !== 'trading') {
            return response()->json(['message' => 'الشركة ليست متداولة الآن'], 422);
        }
        if (DB::table('assemblies')->where('company_id', $company->id)->whereIn('status', ['voting', 'approved'])->exists()) {
            return response()->json(['message' => 'للشركة جمعية أو توزيع لم ينته بعد'], 422);
        }

        $id = Assemblies::announce($company, $data, $request->user()->id);
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'assembly.announce',
            'details' => json_encode($data + ['id' => $id], JSON_UNESCAPED_UNICODE), 'ip' => $request->ip()]);

        return response()->json(['id' => $id], 201);
    }

    /** The board withdraws its recommendation before the meeting. */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $a = DB::table('assemblies')->find($id);
        abort_if($a === null, 404, 'الجمعية غير موجودة');
        if ($a->status !== 'voting') {
            return response()->json(['message' => 'لا يمكن سحب التوصية بعد انعقاد الجمعية'], 409);
        }
        $company = DB::table('companies')->find($a->company_id);
        DB::transaction(function () use ($a, $company, $request) {
            DB::table('assemblies')->where('id', $a->id)->update(['status' => 'cancelled', 'decided_at' => now()]);
            DB::table('news')->insert(['company_id' => $company->id, 'created_by' => $request->user()->id,
                'title' => "مجلس إدارة {$company->name} يسحب توصيته ويلغي الدعوة إلى الجمعية", 'body' => 'التوصية المسحوبة: '.Assemblies::describe($a).'.']);
        });

        return response()->json(['status' => 'cancelled']);
    }
}
