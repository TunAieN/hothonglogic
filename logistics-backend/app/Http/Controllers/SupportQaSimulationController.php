<?php

namespace App\Http\Controllers;

use App\Models\CaseResolution;
use App\Models\SupportCase;
use App\Services\Support\SupportCaseService;
use App\Services\Support\SupportQaContext;
use App\Support\BusinessWriteGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupportQaSimulationController extends Controller
{
    private function authorizeQa(Request $r): void
    {
        abort_unless(app(SupportQaContext::class)->available($r->user()), 403, 'Chỉ mô phỏng trên MySQL QA cô lập bằng Super Admin.');
    }

    private function fingerprint(SupportCase $case): string
    {
        $resolution = CaseResolution::where('support_case_id', $case->id)->first();
        return hash('sha256', json_encode([$case->only(['id', 'version', 'status']), $resolution?->attributesToArray(), $case->workItems()->orderBy('id')->get(['id', 'version', 'status'])->toArray()]));
    }

    public function show(Request $r, int $case)
    {
        $this->authorizeQa($r);
        $case = SupportCase::findOrFail($case);
        $fingerprint = $this->fingerprint($case);
        return response()->json([
            'fingerprint' => $fingerprint, 'actual_status' => $case->status,
            'events' => $case->actions()->where('action', 'qa_simulation')->with('author')->orderBy('id')->get()->map(fn ($e) => ['id' => $e->id, 'actor' => $e->author?->name, 'data' => $e->data, 'created_at' => $e->created_at]),
            'stage' => $case->actions()->where('action', 'qa_simulation')->where('data->fingerprint', $fingerprint)->latest('id')->first()?->data['decision'] ?? null,
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $r, int $case)
    {
        $this->authorizeQa($r);
        BusinessWriteGuard::assertEnabled(__METHOD__);
        abort_unless($r->attributes->get('support_qa_context'), 422, 'Chọn ngữ cảnh kiểm thử trước khi mô phỏng.');
        $data = $r->validate([
            'decision' => 'required|in:approve,reject,execute,conclude', 'fingerprint' => 'required|string|size:64',
            'reason' => 'required|string|min:10|max:4000', 'idempotency_key' => 'required|uuid',
            'actor_user_id' => 'prohibited', 'approved_by' => 'prohibited', 'is_qa_simulation' => 'prohibited',
        ]);
        DB::transaction(function () use ($case, $data, $r) {
            $case = SupportCase::lockForUpdate()->findOrFail($case);
            $hash = hash('sha256', json_encode($data));
            if ($existing = $case->actions()->where('action', 'qa_simulation')->where('data->request_key', $data['idempotency_key'])->first()) {
                abort_unless($existing->user_id === $r->user()->id && ($existing->data['request_hash'] ?? '') === $hash, 409, 'Mã mô phỏng đã dùng với nội dung khác.');
                return;
            }
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Hồ sơ thật đã kết thúc.');
            abort_unless(hash_equals($this->fingerprint($case), $data['fingerprint']), 409, 'Dữ liệu thật đã thay đổi; tải lại mô phỏng.');
            $resolution = CaseResolution::where('support_case_id', $case->id)->lockForUpdate()->first();
            abort_unless($resolution && $resolution->evidence_attachment_id && trim($resolution->findings) !== '', 422, 'Cần phương án và chứng cứ QA trước khi mô phỏng quyết định.');
            abort_if($case->workItems()->where('required', true)->whereNotIn('status', ['completed', 'rejected'])->exists(), 422, 'Còn công việc bắt buộc chưa trả kết quả.');
            $previous = $case->actions()->where('action', 'qa_simulation')->where('data->fingerprint', $data['fingerprint'])->latest('id')->first()?->data['decision'] ?? null;
            $allowed = match ($data['decision']) {
                'approve', 'reject' => $previous === null,
                'execute' => $previous === 'approve',
                'conclude' => in_array($previous, ['execute', 'reject'], true),
            };
            abort_unless($allowed, 422, 'Thứ tự mô phỏng không hợp lệ hoặc đã có quyết định.');
            // Deliberately writes ONLY an internal event/audit. Never approves a resolution,
            // cancels an Order, changes real case status, or creates financial/stock records.
            app(SupportCaseService::class)->record($case, 'qa_simulation', [
                'fingerprint' => $data['fingerprint'], 'request_key' => $data['idempotency_key'], 'request_hash' => $hash,
                'decision' => $data['decision'], 'reason' => $data['reason'], 'is_qa_simulation' => true,
                'before' => ['simulation_stage' => $previous, 'actual_case_status' => $case->status],
                'after' => ['simulation_stage' => $data['decision'], 'actual_case_status' => $case->status, 'ledger_written' => false, 'source_executed' => false],
                'resolution_id' => $resolution->id, 'resolution_version' => $resolution->version,
            ], $r->user()->id, null, true);
        }, 3);
        return response()->json(['ok' => true, 'is_qa_simulation' => true, 'ledger_written' => false, 'source_executed' => false]);
    }
}
