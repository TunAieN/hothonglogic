<?php

namespace App\Http\Controllers;

use App\Exceptions\CnPackageInputException;
use App\GraphQL\Resolvers\CnBatchResolver;
use App\Models\CnBatch;
use App\Services\Auth\PermissionService;
use App\Services\Warehouses\China\ImportTaxEstimate;
use App\Support\BusinessWriteGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

final class BatchImportTaxController extends Controller
{
    public function __construct(private ImportTaxEstimate $tax, private PermissionService $permissions) {}

    private function authorizeBatch(Request $request, CnBatch $batch): void
    {
        $this->permissions->authorize($request->user(), 'cn_batches.read');
        $this->permissions->authorize($request->user(), 'cn_batches.tax_read');
        try {
            app(CnBatchResolver::class)->show(null, ['id' => $batch->id]);
        } catch (CnPackageInputException $e) {
            abort($e->status, $e->getMessage());
        }
        abort_unless(Schema::hasTable('batch_customs_tax_calculations'), 503, 'Chưa có schema bản tính thuế.');
    }

    public function show(Request $request, CnBatch $batch): JsonResponse
    {
        $this->authorizeBatch($request, $batch);
        $result = $this->tax->view($batch);
        $result['can_edit'] = $result['status'] !== 'confirmed' && $result['eligible'] && BusinessWriteGuard::enabled()
            && $this->permissions->allows($request->user(), 'cn_batches.tax_calculate');
        $result['can_confirm'] = $result['status'] === 'estimated' && $result['eligible'] && $result['customs_record_id']
            && ! $result['confirmation_blocker'] && ! $result['signoff_blocker'] && BusinessWriteGuard::enabled()
            && $this->permissions->allows($request->user(), 'cn_batches.journey_read')
            && $this->permissions->allows($request->user(), 'cn_batches.customs_import');
        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, CnBatch $batch): JsonResponse
    {
        $this->authorizeBatch($request, $batch);
        $this->permissions->authorize($request->user(), 'cn_batches.tax_calculate');
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $amount = ['nullable', 'string', 'regex:/\A[0-9]{1,13}\z/'];
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'request_key' => ['required', 'uuid'],
            'cargo_token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'items' => ['present', 'array', 'list', 'max:10000'],
            'items.*' => ['required', 'array:id,duty,vat'],
            'items.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.duty' => $amount,
            'items.*.vat' => $amount,
        ]);
        $data['version'] = (int) $data['version'];
        return response()->json($this->tax->saveDirect($batch, $request->user(), $data))->header('Cache-Control', 'private, no-store');
    }
    public function confirm(Request $request, CnBatch $batch): JsonResponse
    {
        $this->authorizeBatch($request, $batch);
        $this->permissions->authorize($request->user(), 'cn_batches.journey_read');
        $this->permissions->authorize($request->user(), 'cn_batches.customs_import');
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $data = $request->validate([
            'customs_record_id' => ['required', 'integer', 'min:1'],
            'tax_version' => ['required', 'integer', 'min:1'],
            'cargo_token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'request_key' => ['required', 'uuid'],
            'tax_reconciled' => ['required', 'accepted'],
            'tax_obligation' => ['required', \Illuminate\Validation\Rule::in(ImportTaxEstimate::OBLIGATIONS)],
            'note' => ['nullable', 'string', 'max:4000'],
        ]);
        abort_if($data['tax_obligation'] === 'other_eligibility' && trim($data['note'] ?? '') === '', 422,
            'Cần ghi rõ căn cứ đủ điều kiện thông quan theo quy định khác.');
        $data['request_hash'] = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $this->tax->confirm($batch, $request->user(), $data);
        return response()->json(['status' => 'confirmed'])->header('Cache-Control', 'private, no-store');
    }

}
