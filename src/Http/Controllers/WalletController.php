<?php

declare(strict_types=1);

namespace Moffhub\Billing\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Moffhub\Billing\Enums\WalletTransactionType;
use Moffhub\Billing\Http\Requests\StoreWalletTopUpRequest;
use Moffhub\Billing\Http\Resources\PaymentResource;
use Moffhub\Billing\Http\Resources\WalletTransactionResource;
use Moffhub\Billing\Models\WalletTransaction;
use Moffhub\Billing\Services\WalletService;
use Moffhub\Billing\Services\WalletTopUpService;

class WalletController extends BillingController
{
    public function __construct(
        protected WalletService $wallets,
        protected WalletTopUpService $topUps,
    ) {}

    /**
     * The caller's balance (0 when no wallet exists yet).
     */
    public function show(Request $request): JsonResponse
    {
        $billable = $this->resolveBillable($request);

        if ($billable === null) {
            return response()->json(['message' => 'No billable entity found.'], 404);
        }

        $wallet = $this->wallets->findWallet($billable);

        return response()->json([
            'data' => [
                'balance' => $wallet->balance ?? 0,
                'low_balance_threshold' => $wallet?->low_balance_threshold,
            ],
        ]);
    }

    /**
     * The ledger, newest first.
     */
    public function transactions(Request $request): JsonResponse
    {
        $billable = $this->resolveBillable($request);

        if ($billable === null) {
            return response()->json(['message' => 'No billable entity found.'], 404);
        }

        $request->validate([
            'type' => ['sometimes', 'string', 'in:'.implode(',', array_map(fn (WalletTransactionType $type): string => $type->value, WalletTransactionType::cases()))],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $wallet = $this->wallets->findWallet($billable);

        $page = WalletTransaction::query()
            ->where('wallet_id', $wallet->id ?? 0)
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->input('type')))
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 15));

        return response()->json([
            'data' => WalletTransactionResource::collection($page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * The credit packs on offer.
     */
    public function packs(): JsonResponse
    {
        return response()->json(['data' => array_values($this->topUps->packs())]);
    }

    /**
     * Start a top-up. The wallet is credited when the payment completes.
     */
    public function topUp(StoreWalletTopUpRequest $request): JsonResponse
    {
        $billable = $this->resolveBillable($request);

        if ($billable === null) {
            return response()->json(['message' => 'No billable entity found.'], 404);
        }

        $optionsRaw = $request->input('options', []);
        $provider = $request->input('provider');
        $pack = $request->input('pack');
        $currency = $request->input('currency');

        try {
            $payment = $this->topUps->start(
                $billable,
                is_string($pack) ? $pack : null,
                is_string($provider) ? $provider : null,
                is_array($optionsRaw) ? $optionsRaw : [],
                $request->filled('credits') ? $request->integer('credits') : null,
                $request->filled('price') ? $request->integer('price') : null,
                is_string($currency) ? $currency : null,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => $payment->isCompleted() ? 'Top-up completed.' : ($payment->status->value === 'failed' ? 'Top-up failed.' : 'Top-up initiated.'),
            'data' => new PaymentResource($payment),
        ], $payment->status->value === 'failed' ? 422 : 201);
    }
}
