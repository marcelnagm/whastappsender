<?php

namespace App\Http\Controllers\Api;

use App\Models\Deal;
use App\Models\ErpConnection;
use App\Services\Erp\Erp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** SAP Business One connection: items to products, customers to contacts, won deals to sales orders. */
class ErpController extends ApiController
{
    private function conn(): ?ErpConnection
    {
        return ErpConnection::where('user_id', Auth::id())->first();
    }

    public function show()
    {
        return $this->success(['connection' => $this->conn()]);
    }

    public function connect(Request $r, Erp $erp)
    {
        $d = $r->validate(['base_url' => 'required|url|max:255', 'company_db' => 'required|string|max:80', 'username' => 'required|string|max:80', 'password' => 'required|string|max:200', 'push_orders' => 'sometimes|boolean']);
        try {
            return $this->success($erp->connect((int) Auth::id(), $d), 'Connected');
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    public function disconnect()
    {
        ErpConnection::where('user_id', Auth::id())->delete();

        return $this->success(['disconnected' => true]);
    }

    public function sync(Erp $erp)
    {
        $c = $this->conn();
        if (! $c) {
            return $this->error('ERP not connected', 404);
        }
        try {
            return $this->success($erp->sync($c));
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), 502);
        }
    }

    public function pushDeal(Erp $erp, int $deal)
    {
        $c = $this->conn();
        if (! $c) {
            return $this->error('ERP not connected', 404);
        }
        $d = Deal::where('user_id', Auth::id())->findOrFail($deal);
        try {
            return $this->success(['order_ref' => $erp->pushDeal($c, $d)]);
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), 502);
        }
    }
}
