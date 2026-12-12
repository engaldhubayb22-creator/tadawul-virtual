<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ledger;
use App\Services\Networth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Liquidity packages: extra virtual cash a member can ask for. The site takes
 * no payment itself: the member sends a request, and the admin approves it
 * once the price has been settled with them. Approved cash counts as money
 * put in, never as a trading gain.
 */
class PackageController extends Controller
{
    private const OPEN_REQUESTS = 3;

    /** The packages on offer and the member's own requests. */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'packages' => DB::table('liquidity_packages')->where('active', true)->orderBy('sort')->orderBy('amount')->get(['id', 'name', 'amount', 'price', 'note']),
            'requests' => DB::table('liquidity_requests as r')->join('liquidity_packages as p', 'p.id', '=', 'r.package_id')
                ->where('r.user_id', $request->user()->id)->orderByDesc('r.id')->limit(30)
                ->get(['r.id', 'p.name', 'r.amount', 'r.price', 'r.status', 'r.created_at', 'r.decided_at']),
        ]);
    }

    public function request(Request $request, int $id): JsonResponse
    {
        $package = DB::table('liquidity_packages')->where('id', $id)->where('active', true)->first();
        abort_if($package === null, 404, 'الباقة غير متاحة');
        $user = $request->user()->id;
        $open = DB::table('liquidity_requests')->where('user_id', $user)->where('status', 'pending')->count();
        abort_if($open >= self::OPEN_REQUESTS, 422, 'لديك طلبات باقات بانتظار الإدارة. انتظر الرد عليها أولًا');

        DB::table('liquidity_requests')->insert(['user_id' => $user, 'package_id' => $package->id, 'amount' => $package->amount, 'price' => $package->price]);

        return response()->json(['message' => 'أُرسل طلبك للإدارة'], 201);
    }

    // ---- admin ----------------------------------------------------------------

    public function adminIndex(): JsonResponse
    {
        return response()->json([
            'packages' => DB::table('liquidity_packages')->orderBy('sort')->orderBy('amount')->get(),
            'requests' => DB::table('liquidity_requests as r')->join('liquidity_packages as p', 'p.id', '=', 'r.package_id')
                ->join('users as u', 'u.id', '=', 'r.user_id')
                ->orderByRaw("r.status = 'pending' DESC")->orderByDesc('r.id')->limit(100)
                ->get(['r.id', 'u.alias', 'u.mobile', 'p.name', 'r.amount', 'r.price', 'r.status', 'r.created_at', 'r.decided_at']),
        ]);
    }

    public function save(Request $request, ?int $id = null): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'amount' => ['required', 'integer', 'min:100', 'max:100000000000000'],   // virtual cash, halalas
            'price' => ['required', 'integer', 'min:0', 'max:100000000000'],         // real price, halalas
            'note' => ['nullable', 'string', 'max:200'],
            'active' => ['boolean'],
            'sort' => ['integer', 'between:0,1000'],
        ]);
        if ($id === null) {
            $id = DB::table('liquidity_packages')->insertGetId($data);
        } else {
            abort_if(DB::table('liquidity_packages')->where('id', $id)->update($data + ['updated_at' => now()]) === 0
                && ! DB::table('liquidity_packages')->where('id', $id)->exists(), 404, 'الباقة غير موجودة');
        }
        $this->audit($request, 'package.save', ['id' => $id] + $data);

        return response()->json(['id' => $id]);
    }

    /** Approve (the cash is deposited) or reject a member's request. */
    public function decide(Request $request, int $id): JsonResponse
    {
        $action = $request->validate(['action' => ['required', 'in:approve,reject']])['action'];

        return DB::transaction(function () use ($request, $id, $action) {
            $r = DB::table('liquidity_requests')->where('id', $id)->lockForUpdate()->first();
            abort_if($r === null, 404, 'الطلب غير موجود');
            abort_if($r->status !== 'pending', 422, 'سبق الرد على هذا الطلب');
            if ($action === 'approve') {
                $treasury = (int) DB::table('ledger_accounts')->where('kind', 'sys_treasury')->value('id');
                Ledger::move($treasury, Ledger::account((int) $r->user_id, 'cash'), (int) $r->amount, 'liquidity_package', (int) $r->id);
                Networth::flow((int) $r->user_id, (int) $r->amount, 'package');
            }
            DB::table('liquidity_requests')->where('id', $id)->update([
                'status' => $action === 'approve' ? 'approved' : 'rejected', 'decided_at' => now(), 'decided_by' => $request->user()->id,
            ]);
            $this->audit($request, 'package.'.$action, ['request_id' => $id, 'user_id' => $r->user_id, 'amount' => $r->amount]);

            return response()->json(['ok' => true]);
        });
    }

    private function audit(Request $request, string $action, array $details): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => $request->user()->id, 'action' => $action,
            'details' => json_encode($details, JSON_UNESCAPED_UNICODE), 'ip' => $request->ip(),
        ]);
    }
}
