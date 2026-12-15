<?php

namespace App\Services\Erp;

use App\Models\Deal;
use App\Models\ErpConnection;

/** Account-level entry point: connect, test, sync and push orders. */
class Erp
{
    public function connect(int $ownerId, array $d): ErpConnection
    {
        $c = ErpConnection::updateOrCreate(['user_id' => $ownerId], [
            'type' => 'sap_b1', 'base_url' => rtrim($d['base_url'], '/'), 'company_db' => $d['company_db'], 'username' => $d['username'],
            'password' => $d['password'], 'push_orders' => $d['push_orders'] ?? true, 'status' => 'connected', 'last_error' => null,
        ]);
        $sap = new SapB1($c);
        try {
            $sap->logout($sap->login()); // fail early on bad credentials
        } catch (\Throwable $e) {
            $c->update(['status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 500)]);
            throw $e;
        }

        return $c->fresh();
    }

    public function sync(ErpConnection $c): array
    {
        $sap = new SapB1($c);
        try {
            $sid = $sap->login();
            $res = ['products' => $sap->syncItems($sid), 'contacts' => $sap->syncCustomers($sid), 'orders' => $c->push_orders ? $this->pushWon($sap, $sid, $c) : 0];
            $sap->logout($sid);
            $c->update(['status' => 'connected', 'last_error' => null, 'last_sync_at' => now(), 'last_result' => $res]);

            return $res;
        } catch (\Throwable $e) {
            $c->update(['status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 500)]);
            throw $e;
        }
    }

    private function pushWon(SapB1 $sap, string $sid, ErpConnection $c): int
    {
        $n = 0;
        foreach (Deal::where('user_id', $c->user_id)->where('status', 'won')->whereNull('erp_order_ref')->limit(100)->get() as $deal) {
            try {
                $sap->pushOrder($sid, $deal);
                $n++;
            } catch (\Throwable $e) {
                $deal->forceFill(['erp_error' => mb_substr($e->getMessage(), 0, 500)])->saveQuietly();
            }
        }

        return $n;
    }

    public function pushDeal(ErpConnection $c, Deal $deal): string
    {
        $sap = new SapB1($c);
        $sid = $sap->login();
        try {
            return (string) $sap->pushOrder($sid, $deal);
        } catch (\Throwable $e) {
            $deal->forceFill(['erp_error' => mb_substr($e->getMessage(), 0, 500)])->saveQuietly();
            throw $e;
        } finally {
            $sap->logout($sid);
        }
    }
}
