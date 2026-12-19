<?php

namespace App\Services\Shipping;

use App\Models\{AuditLog, Customer, PaymentVoucher, ShippingTask, VnPackage};
use Illuminate\Support\Facades\{Auth, Crypt, DB, Storage, Validator};
use Illuminate\Support\Str;
use GraphQL\Error\UserError;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PickupDraft
{
    // The latest event is the only editable version. An earlier version cannot authorize a handover.
    public function resolve($_, array $args): string
    {
        $created = [];
        $removed = [];
        try {
            $response = DB::transaction(function () use ($args, &$created, &$removed) {
                $id = (int)$args['task'];
                $task = ShippingTask::whereKey($id)->lockForUpdate()->firstOrFail();
                if ($task->status==='completed') return $this->record($task,$args);
                // Never forward a submitted passcode to this status-only check.
                $started = now()->timestamp;
                $proof = app(PickupPass::class)->verify(null, ['task'=>$id, 'warehouse'=>$args['warehouse']]);
                if ($proof['status'] !== 'verified') return ['error'=>'Cần xác minh lại mã nhận hàng.'];
                $until = $started + $proof['seconds'];
                $slip = $task->exportSlip;
                $customer = Customer::findOrFail($slip->customer_id);
                $parcels = VnPackage::with('cnPackage.order')->whereKey($slip->items->pluck('vn_package_id'))
                    ->orderBy('id')->get();
                $latest = AuditLog::where('entity_type','PickupDraft')->where('entity_id',$id)
                    ->latest('id')->lockForUpdate()->first();
                $version = $latest?->id ?? 0;
                $state = $latest
                    ? json_decode(Crypt::decryptString($latest->after_data['sealed']), true, flags: JSON_THROW_ON_ERROR)
                    : ['task'=>$id,'warehouse'=>(int)$task->vn_warehouse_id,'customer'=>$customer->id,
                        'kind'=>'owner','name'=>$customer->name,'phone'=>$customer->phone,'authority'=>'',
                        'checks'=>[],'issues'=>[],'photos'=>[],'note'=>'','complete'=>false];
                abort_unless($state['task']===$id && $state['warehouse']===(int)$task->vn_warehouse_id
                    && $state['customer']===$customer->id,409);
                $previous = $state['photos'];
                $saving = isset($args['input']);
                if ($saving) {
                    $raw = $args['input'];
                    abort_if(strlen($raw)>14500000,422);
                    $data = json_decode($raw,true,flags:JSON_THROW_ON_ERROR);
                    $input = Validator::make(['form'=>$data], [
                        'form'=>'required|array:version,kind,name,phone,authority,note,checks,issues,keep,images',
                        'form.version'=>'required|integer|min:0','form.kind'=>'required|in:owner,proxy',
                        'form.name'=>'nullable|string|max:120','form.phone'=>'nullable|string|max:25',
                        'form.authority'=>'nullable|string|max:500','form.note'=>'nullable|string|max:1500',
                        'form.checks'=>'present|array','form.checks.*'=>'array:id,checked,condition',
                        'form.checks.*.id'=>'required|integer|distinct','form.checks.*.checked'=>'required|boolean',
                        'form.checks.*.condition'=>'required|in:ok,missing,wrong,damaged',
                        'form.issues'=>'present|array|max:30','form.issues.*'=>'required|string|max:160',
                        'form.keep'=>'present|array|max:5','form.keep.*'=>'string|distinct',
                        'form.images'=>'present|array|max:5','form.images.*'=>'required|string|max:2796300',
                    ])->validate()['form'];
                    if ($input['version']!==$version) throw new UserError('Hồ sơ đã được lưu ở phiên khác. Đóng và mở lại để xem bản mới.');
                    $checks = collect($input['checks']);
                    abort_unless($checks->pluck('id')->sort()->values()->all()===$parcels->modelKeys(),422);
                    $proxy = $input['kind']==='proxy';
                    $state['kind'] = $input['kind'];
                    $state['name'] = trim((string)($proxy ? ($input['name']??'') : $customer->name));
                    $state['phone'] = trim((string)($proxy ? ($input['phone']??'') : $customer->phone));
                    $state['authority'] = $proxy ? trim($input['authority']??'') : '';
                    $state['note'] = trim($input['note']??'');
                    $state['checks'] = $checks->values()->all();
                    $state['issues'] = array_values($input['issues']);
                    abort_if(count($input['keep'])+count($input['images'])>5 || array_diff($input['keep'],array_keys($previous)),422);
                    $state['photos'] = array_intersect_key($previous,array_flip($input['keep']));
                    foreach (array_diff_key($previous,$state['photos']) as $key=>$meta) $removed[] = $this->path($id,$key);
                    foreach ($input['images'] as $image) {
                        [$mime,$bytes] = $this->decode($image);
                        $key = (string)Str::uuid();
                        $path = $this->path($id,$key);
                        $created[] = $path;
                        if (!Storage::disk('local')->put($path,Crypt::encryptString($bytes),'private')) {
                            throw new UserError('Không lưu được ảnh. Hồ sơ chưa thay đổi.');
                        }
                        $state['photos'][$key] = ['mime'=>$mime,'hash'=>hash('sha256',$bytes)];
                    }
                    $state['complete'] = mb_strlen($state['name'])>=2
                        && preg_match('/^\+?[0-9]{8,15}$/D',preg_replace('/[\s.()-]/','',$state['phone']))
                        && (!$proxy || $state['authority']!=='') && !$state['issues'] && count($state['photos'])>0
                        && $checks->isNotEmpty() && $checks->every(fn($c)=>$c['checked']===true && $c['condition']==='ok');
                }
                $photos = $this->photos($id,$state['photos']);
                if ($saving) {
                    $latest = AuditLog::create(['entity_type'=>'PickupDraft','entity_id'=>$id,'user_id'=>Auth::id(),
                        'action'=>$version ? 'pickup_draft_edited' : 'pickup_draft_created','created_at'=>now(),
                        'after_data'=>['previous'=>$version,'warehouse_id'=>$state['warehouse'],'complete'=>$state['complete'],
                            'photo_count'=>count($photos),'sealed'=>Crypt::encryptString(json_encode($state,JSON_THROW_ON_ERROR))]]);
                }
                $vouchers = PaymentVoucher::whereKey($parcels->pluck('payment_voucher_id')->unique())->get();
                $result = ['version'=>$latest?->id ?? 0, 'savedAt'=>$latest?->created_at?->toIso8601String(),
                    'editor'=>$latest?->user?->name,'staff'=>Auth::user()->name,'warehouse'=>$task->warehouse->name,
                    'owner'=>['name'=>$customer->name,'phone'=>$customer->phone],
                    'parcels'=>$parcels->map(fn($p)=>['id'=>$p->id,'order'=>$p->cnPackage->order->order_code,
                        'code'=>$p->tracking_number_snapshot,'weight'=>$p->actual_weight]),
                    'payment'=>['codes'=>$vouchers->pluck('voucher_code'),'total'=>$vouchers->sum('subtotal'),
                        'paid'=>$vouchers->sum('paid_amount'),'deposit'=>$vouchers->sum('deposit_applied'),
                        'credit'=>$vouchers->sum('customer_credit_applied'),'remaining'=>$vouchers->sum('remaining_amount')],
                    'form'=>array_intersect_key($state,array_flip(['kind','name','phone','authority','checks','issues','note'])),
                    'complete'=>$state['complete'],'photos'=>$photos];
                if (now()->timestamp >= $until) throw new UserError('Xác minh đã hết hạn. Vui lòng xác minh lại.');
                $result['blocked'] = $this->blocked($parcels) || $vouchers->contains(fn($v)=>$v->cancelled_at || (float)$v->remaining_amount!==0.0
                    || ($v->financial_version && (int)app(\App\Services\Finance\PaymentAllocationService::class)->position($v)['remaining_vnd']!==0));
                if (isset($args['version'])) return $this->finish($task,$slip,$parcels,$state,$args,$result,$until);
                return $result;
            });
        } catch (\Throwable $e) {
            $this->cleanup($created);
            if ($e instanceof UserError) throw $e;
            if ($e instanceof HttpException && $e->getStatusCode()===403) throw new UserError('Không đúng quyền, nhân viên hoặc kho.');
            throw new UserError('Không thể mở hoặc lưu hồ sơ. Kiểm tra xác minh, kiện hàng và định dạng ảnh.');
        }
        $this->cleanup($removed);
        if (isset($response['error'])) throw new UserError($response['error']);
        return json_encode($response,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }

    private function record(ShippingTask $task,array $args): array
    {
        $actor = \App\Models\User::with('role')->whereKey(Auth::id())->lockForUpdate()->firstOrFail();
        abort_unless($actor->status==='active' && (int)$task->delivery_staff_id===$actor->id
            && $task->delivery_method===PickupDispatch::METHOD && (int)$task->vn_warehouse_id===(int)$args['warehouse'],403);
        app(\App\Services\Auth\PermissionService::class)->authorize($actor,'shipping_tasks.read');
        $event = AuditLog::where('entity_type','PickupRecord')->where('entity_id',$task->id)->firstOrFail();
        $result = json_decode(Crypt::decryptString($event->after_data['sealed']),true,flags:JSON_THROW_ON_ERROR);
        abort_if(isset($args['input']) || $result['record']['task']!==$task->task_code
            || $result['record']['actor']!==$actor->id,409);
        if (isset($args['version'])) {
            app(\App\Services\Auth\PermissionService::class)->authorize($actor,'shipping_tasks.update');
            abort_unless($args['confirmed']===true && (string)$args['version']===(string)$result['version'],409);
        }
        $result['photos'] = $this->photos($task->id,$result['photos']);
        return $result;
    }

    private function blocked($parcels): bool
    {
        $orders = $parcels->map(fn($p)=>$p->cnPackage->order)->unique('id');
        foreach ($orders as $order) {
            if ($order->service_order_kind==='consignment'
                && !app(\App\Services\Orders\ConsignmentReadiness::class)->inspect($order)['ready_for_dispatch']) return true;
        }
        return $orders->contains(fn($o)=>in_array($o->status,['cancelled','returned','refunded','completed','delivered'],true))
            || (bool)\App\Models\SupportCase::whereNotIn('status',['closed','resolved','cancelled'])
                ->where(fn($q)=>$q->whereIn('order_id',$orders->pluck('id'))
                    ->orWhereIn('cn_package_id',$parcels->pluck('cn_package_id'))
                    ->orWhereIn('vn_package_id',$parcels->modelKeys()))->lockForUpdate()->first();
    }

    // Runs only under the task, voucher, request, slip, order and parcel locks acquired by verify().
    private function finish($task,$slip,$parcels,$state,$args,$result,$until): array
    {
        $checks = collect($state['checks']);
        if (!$args['confirmed'] || !$result['version'] || (string)$args['version']!==(string)$result['version']
            || !$result['complete'] || $result['blocked'] || $state['issues'] || !$state['photos']
            || $checks->pluck('id')->sort()->values()->all()!==$parcels->modelKeys()
            || !$checks->every(fn($c)=>$c['checked']===true && $c['condition']==='ok')
            || ($state['kind']==='owner' && ($state['name']!==trim($result['owner']['name']) || $state['phone']!==trim($result['owner']['phone'])))
            || ($state['kind']==='proxy' && !trim($state['authority']))) {
            throw new UserError('Hồ sơ chưa đủ điều kiện hoặc đã thay đổi. Vui lòng kiểm tra lại.');
        }
        $proof = AuditLog::where('entity_type','PickupPass')->where('entity_id',$task->id)->latest('id')->lockForUpdate()->firstOrFail();
        $at = now();
        abort_unless($proof->action==='pickup_verified' && (int)$proof->user_id===Auth::id() && $at->timestamp<$until,409);
        $result['record'] = ['number'=>'BBBG-'.$task->task_code,'task'=>$task->task_code,'export'=>$slip->export_code,
            'actor'=>Auth::id(),'at'=>$at->toIso8601String(),'verified'=>$proof->created_at->toIso8601String(),
            'address'=>$task->warehouse->address];
        $snapshot = $result;
        $snapshot['photos'] = $state['photos'];
        $task->update(['status'=>'completed']);
        $slip->update(['status'=>'delivered']);
        $task->deliveryRequests()->update(['status'=>'delivered']);
        $ids = $parcels->modelKeys();
        abort_unless(VnPackage::whereKey($ids)->where('delivery_status','export_preparing')
            ->update(['delivery_status'=>'delivered'])===count($ids),409);
        foreach (\App\Models\PaymentCollectionAuthorization::where('shipping_task_id',$task->id)->whereIn('payment_voucher_id',$parcels->pluck('payment_voucher_id'))->lockForUpdate()->get() as $auth) {
            abort_unless($auth->method==='pickup' && !$auth->handed_over_at && !$auth->returned_at,409);
            $auth->update(['handed_over_at'=>$at,'delivered_at'=>$at,'receipt_confirmed_at'=>$at,'pickup_code'=>null]);
        }
        app(PickupPass::class)->cancel($task);
        $audit = ['entity_id'=>$task->id,'user_id'=>Auth::id(),'created_at'=>$at];
        AuditLog::create($audit+['entity_type'=>'PickupRecord','action'=>'pickup_record_sealed',
            'after_data'=>['version'=>$result['version'],'sealed'=>Crypt::encryptString(json_encode($snapshot,JSON_THROW_ON_ERROR))]]);
        AuditLog::create($audit+['entity_type'=>'ShippingTask','action'=>'pickup_handover_completed',
            'after_data'=>['from'=>PickupDispatch::READY,'to'=>'completed','package_ids'=>$ids,'export_id'=>$slip->id]]);
        $completed = app(\App\Services\Orders\ConsignmentDelivery::class)->synchronize($ids);
        foreach ($parcels->map(fn($p)=>$p->cnPackage->order)->unique('id') as $order) {
            if ($order->service_order_kind==='consignment' && in_array($order->id,$completed,true)) continue;
            app(\App\Services\Payments\CustomerNotificationService::class)->create([
                'customer_id'=>$order->customer_id,'order_id'=>$order->id,'type'=>'pickup_received',
                'title'=>'Đã nhận hàng tại kho','body'=>'Đã bàn giao các kiện thuộc nhiệm vụ '.$task->task_code.' của đơn '.$order->order_code.'.',
                'idempotency_key'=>'pickup-received-'.$task->id.'-'.$order->id,'metadata'=>['task_id'=>$task->id]]);
        }
        return $result;
    }

    private function photos(int $id,array $refs): array
    {
        $photos = [];
        foreach ($refs as $key=>$meta) {
            $bytes = Crypt::decryptString(Storage::disk('local')->get($this->path($id,$key)));
            abort_unless(hash_equals($meta['hash'],hash('sha256',$bytes)),409);
            $photos[] = ['id'=>$key,'src'=>'data:'.$meta['mime'].';base64,'.base64_encode($bytes)];
        }
        return $photos;
    }

    private function path(int $task,string $key): string
    {
        abort_unless(Str::isUuid($key),422);
        return "private/pickup-drafts/$task/$key.enc";
    }

    private function cleanup(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                if (Storage::disk('local')->delete($path)) continue;
            } catch (\Throwable) {}
            logger()->warning('Pickup draft cleanup failed',['path'=>$path]);
        }
    }

    private function decode(string $data): array
    {
        $error = 'Chọn ảnh JPG, PNG hoặc WEBP hợp lệ, tối đa 2 MB và 16 triệu điểm ảnh.';
        if (!preg_match('~^data:(image/(?:jpeg|png|webp));base64,~',$data,$m)) throw new UserError($error);
        $bytes = base64_decode(substr($data,strlen($m[0])),true);
        if (!$bytes || strlen($bytes)>2097152) throw new UserError($error);
        $info = @getimagesizefromstring($bytes);
        if (!$info || $info['mime']!==$m[1] || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)!==$m[1]
            || $info[0]*$info[1]>16000000 || !@imagecreatefromstring($bytes)) throw new UserError($error);
        return [$m[1],$bytes];
    }
}
