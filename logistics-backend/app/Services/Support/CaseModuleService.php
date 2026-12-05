<?php

namespace App\Services\Support;

use App\Models\SupportCase;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class CaseModuleService
{
    public static function incident(SupportCase $case): bool
    {
        return in_array($case->type, ['cn_warehouse', 'vn_warehouse'], true) || str_starts_with($case->source_key ?? '', 'incident:');
    }

    public function scope(Builder $query, string $module): Builder
    {
        return $query->where(function ($q) use ($module) {
            if ($module === 'incidents') {
                $q->whereIn('type', ['cn_warehouse', 'vn_warehouse'])->orWhere('source_key', 'like', 'incident:%');
            } else {
                $q->whereIn('type', ['support', 'cancel', 'refund'])->where(fn ($q) => $q->whereNull('source_key')->orWhere('source_key', 'not like', 'incident:%'));
            }
        });
    }

    public function linkedIds(SupportCase $case): array
    {
        return $case->actions()->where('action', 'case_linked')->get()->pluck('data.related_id')->filter()->unique()->values()->all();
    }

    public function related(SupportCase $case, User $user): array
    {
        return app(SupportCaseService::class)->scope(SupportCase::whereIn('id', $this->linkedIds($case)), $user)->with(['assignee', 'order'])->get()->map(fn ($c) => [
            'id' => $c->id, 'code' => $c->code, 'title' => $c->title, 'status' => $c->status,
            'result' => $c->result, 'department' => $c->department, 'assignee' => $c->assignee?->only(['id', 'name']),
            'updated_at' => $c->updated_at?->toISOString(), 'module' => self::incident($c) ? 'incidents' : 'customer',
            'url' => (self::incident($c) ? '/incident-management' : '/customer-support').'?case='.$c->id,
            'work_items' => $c->workItems()->get(['id', 'title', 'department', 'status', 'result', 'evidence_attachment_id', 'updated_at'])->map(fn ($work) => app(SupportWorkAccess::class)->present($work, $user)),
        ])->all();
    }

    public function link(SupportCase $case, SupportCase $related, User $user): void
    {
        app(SupportCaseService::class)->authorize($user, $case);
        app(SupportCaseService::class)->authorize($user, $related, 'read');
        abort_unless(self::incident($case) !== self::incident($related), 422, 'Liên kết một yêu cầu khách với một sự cố; không đổi loại hồ sơ.');
        $shared = ($case->order_id && $case->order_id === $related->order_id)
            || ($case->cn_package_id && $case->cn_package_id === $related->cn_package_id)
            || ($case->vn_package_id && $case->vn_package_id === $related->vn_package_id);
        abort_unless($shared && (! $case->customer_id || ! $related->customer_id || $case->customer_id === $related->customer_id), 422, 'Cần cùng đơn hoặc kiện nguồn và không khác khách hàng.');
        DB::transaction(function () use ($case, $related, $user) {
            $locked = SupportCase::whereIn('id', [$case->id, $related->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ([[$case->id, $related->id], [$related->id, $case->id]] as [$from, $to]) {
                $source = $locked[$from];
                if (! in_array($to, $this->linkedIds($source))) {
                    abort_if(in_array($source->status, ['closed', 'rejected'], true), 422, 'Không thêm liên kết vào hồ sơ đã kết thúc.');
                    app(SupportCaseService::class)->record($source, 'case_linked', ['related_id' => $to], $user->id, null, true);
                    $source->increment('version');
                }
            }
        });
    }
}
