<?php

namespace App\Modules\Financial\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Financial\Models\AccountSettlement;
use App\Modules\Financial\Resources\FinancialRecordResource;
use App\Modules\Financial\Services\AccountBalanceListService;
use App\Modules\Financial\Services\AccountSettlementService;
use App\Modules\Setup\Models\Supplier;
use App\Modules\Setup\Requests\SupplierPayableAdjustmentRequest;
use App\Modules\Setup\Requests\SupplierPayableSettlementRequest;
use App\Modules\Setup\Resources\SupplierPayableInvoiceResource;
use App\Modules\Setup\Services\SupplierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

class SupplierPayableController extends Controller
{
    public function __construct(private readonly SupplierService $service) {}

    public function index(Request $request, AccountBalanceListService $balances): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
            'status' => ['nullable', 'string'],
            'preferred_branch_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'string'],
        ]);

        return JsonResource::collection($balances->paginate('supplier', array_filter($filters, fn ($value) => $value !== null), $request->user()));
    }

    public function payables(Request $request, Supplier $supplier): JsonResponse
    {
        return response()->json(['data' => $this->service->payableSummary($supplier, $request->user())]);
    }

    public function outstandingPayableInvoices(Request $request, Supplier $supplier): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        return SupplierPayableInvoiceResource::collection($this->service->outstandingPayableInvoices($supplier, $filters, $request->user()));
    }

    public function settlePayableInvoice(SupplierPayableSettlementRequest $request, Supplier $supplier): JsonResponse|FinancialRecordResource
    {
        $data = $request->validated();
        if (isset($data['purchase_invoice_id'])) {
            $data['business_date'] = $data['settlement_date'];
            if (isset($data['remark'])) {
                $data['description'] = $data['remark'];
            }
            return new FinancialRecordResource($this->service->settlePayableInvoice($supplier, $data, $request->user()));
        }

        return response()->json(['data' => app(AccountSettlementService::class)->create('supplier', $supplier->id, $data, $request->user())]);
    }

    public function reverseSettlement(Request $request, Supplier $supplier, AccountSettlement $settlement): JsonResponse
    {
        abort_unless($settlement->account_type === 'supplier' && (int) $settlement->account_id === (int) $supplier->id, 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return response()->json(['data' => app(AccountSettlementService::class)->reverse($settlement, $data['reason'], $request->user())]);
    }

    public function adjustPayable(SupplierPayableAdjustmentRequest $request, Supplier $supplier): JsonResponse
    {
        $entry = $this->service->adjustPayable($supplier, $request->validated(), $request->user());

        return response()->json(['data' => ['id' => $entry->id, 'supplier_id' => $entry->supplier_id, 'branch_id' => $entry->branch_id, 'entry_type' => $entry->entry_type, 'amount' => $entry->amount, 'currency_code' => $entry->currency_code, 'business_date' => $entry->business_date->toDateString(), 'reference' => $entry->reference]], 201);
    }
}
