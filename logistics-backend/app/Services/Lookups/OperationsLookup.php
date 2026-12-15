<?php

namespace App\Services\Lookups;

use App\Models\{User,Order,SupportCase,PaymentVoucher};
use App\Services\Auth\PermissionService;
use App\Services\Support\{SupportCaseService,CaseWorkflow};
use App\Services\Warehouses\China\CrossBorderBatch;
use Illuminate\Database\Eloquent\{Builder,Model};
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use GraphQL\Error\UserError;

/** Read-only projection. Every edge is permission checked before SQL or serialization. */
final class OperationsLookup
{
    private User $actor;
    private array $specs=[];
    private string $term='';
    private ?Builder $anchors=null;
    private bool $hasConsignments=false;

    public function __construct(private readonly PermissionService $permissions) {}

    public function search(?User $actor, array $args): array
    {
        if (!$actor || $actor->status!=='active') throw new UserError('Phiên đăng nhập không còn hiệu lực.');
        $this->actor=$actor;$this->anchors=null;
        $this->specs=array_filter(LookupCatalog::all(), fn($s)=>$this->permissions->allows($actor,$s[3]));
        if(isset($this->specs['support']) && !array_filter(CaseWorkflow::TYPES,fn($t)=>$this->permissions->allows($actor,'support_cases.'.$t.'.read')))unset($this->specs['support']);
        if(!$this->specs)throw new UserError('Bạn chưa có quyền tra cứu các nghiệp vụ này.');
        $this->term=preg_replace('/\s+/u',' ',trim((string)($args['term']??'')))??'';
        if(mb_strlen($this->term)>120 || ($this->term!=='' && mb_strlen($this->term)<2 && !ctype_digit($this->term)))throw new UserError('Nhập từ 2 đến 120 ký tự, hoặc ID dạng số.');
        $page=(int)($args['page']??1);$first=(int)($args['first']??5);$group=$args['group']??'all';
        if($page<1 || $page>1000 || $first<1 || $first>20)throw new UserError('Giới hạn tra cứu không hợp lệ (tối đa 20 kết quả mỗi nhóm/lần).');
        if($group!=='all' && !isset($this->specs[$group]))throw new UserError('Bạn chưa có quyền tra cứu nhóm dữ liệu được chọn.');
        $this->hasConsignments=$this->term!=='' && $this->allowed('orders') && Schema::hasColumn('orders','service_order_kind');
        if($this->term!=='' && isset($this->specs['orders']))$this->anchors=$this->orderAnchors();
        $groups=[];
        foreach($this->specs as $kind=>$spec){
            if($group!=='all' && $kind!==$group)continue;
            $entry=['key'=>$kind,'category'=>$spec[1],'title'=>$spec[0],'status'=>$this->term===''?'idle':'ready','total'=>null,'page'=>$page,'has_more'=>false,'reference'=>null,'items'=>[]];
            if($this->term!==''){
                try{
                    $query=$this->query($kind);
                    $entry['total']=(clone $query)->count();
                    $this->projection($query,$kind);
                    [$rank,$bindings]=$this->ranking($kind);
                    $rows=$query->selectRaw($rank.' AS lookup_rank',$bindings)->orderBy('lookup_rank')->orderByDesc($query->getModel()->getTable().'.id')->offset(($page-1)*$first)->limit($first)->get();
                    $entry['items']=$rows->map(fn($row)=>$this->present($kind,$row))->all();
                    $entry['has_more']=$page*$first<$entry['total'];
                }catch(\Throwable $e){
                    $ref='LOOKUP-'.strtoupper(bin2hex(random_bytes(6)));
                    // Never log the term, query bindings, bank data or request body.
                    Log::error('operations_lookup.group_failed',['reference'=>$ref,'group'=>$kind,'exception_class'=>$e::class,'error_code'=>(string)$e->getCode(),'frames'=>array_map(fn($f)=>array_intersect_key($f,array_flip(['file','line','class','function'])),array_slice($e->getTrace(),0,12))]);
                    $entry=array_replace($entry,['status'=>'error','total'=>null,'items'=>[],'reference'=>$ref]);
                }
            }
            $groups[]=$entry;
        }
        return ['groups'=>$groups,'searched'=>$this->term!==''];
    }

    private function allowed(string ...$kinds): bool {foreach($kinds as $k)if(!isset($this->specs[$k]))return false;return true;}

    private function scope(Builder|\Illuminate\Database\Eloquent\Relations\Relation $q,string $kind): Builder
    {
        if($q instanceof \Illuminate\Database\Eloquent\Relations\Relation)$q=$q->getQuery();
        if($kind==='batches'){
            if(app(CrossBorderBatch::class)->partnerActor())$q->whereIn('cn_batches.id',app(CrossBorderBatch::class)->partnerBatches()->select('cn_batches.id'));
            else { $assignments=config('cn_warehouse.batch_warehouse_assignments',[]);if(array_key_exists($this->actor->id,$assignments))$q->whereIn('cn_batches.warehouse_id',$assignments[$this->actor->id]); }
        }
        if($kind==='support')app(SupportCaseService::class)->scope($q,$this->actor);
        if($this->hasConsignments && in_array($kind,['orders','cn_tracking'],true)){
            $readOrders=fn($orders)=>app(\App\GraphQL\Resolvers\CnPackageResolver::class)
                ->scopeReadableConsignments($orders, trackingWorkspace: true, actor: $this->actor);
            if($kind==='orders')$readOrders($q);
            if($kind==='cn_tracking')$q->whereHas('order',$readOrders);
        }
        if($kind==='slips')$q->whereNotNull('shipping_task_id');
        return $q;
    }
    private function base(string $kind): Builder {return $this->scope(($this->specs[$kind][2])::query(),$kind);}
    private function pattern(bool $prefix=false): string {return ($prefix?'':'%').str_replace(['!','%','_'],['!!','!%','!_'],$this->term).'%';}
    private function direct(Builder $q,string $kind): void
    {
        $table=$q->getModel()->getTable();$cols=$this->specs[$kind][4];
        $q->where(function(Builder $w)use($kind,$table,$cols){
            $w->whereRaw('1=0');
            if(ctype_digit($this->term) && strlen($this->term)<=18)$w->orWhere($table.'.id',$this->term);
            foreach($cols as $col)$w->orWhereRaw($table.'.'.$col." LIKE ? ESCAPE '!'",[$this->pattern()]);
            if($kind==='customers' && preg_match('/^[+0-9(). -]{5,}$/D',$this->term)){
                $normalized=app(\App\Services\Customers\CustomerInputService::class)->sanitize(['phone'=>$this->term])['phone'];
                $w->orWhereIn($table.'.phone',[$normalized,ltrim($normalized,'+'),'+'.ltrim($normalized,'+')]);
            }
        });
    }

    private function orderAnchors(): Builder
    {
        $edges=[
            ['customers','customer',[]],['purchases','taobaoPurchaseOrders',[]],['cn_tracking','orderTrackings',[]],
            ['cn_packages','cnPackages',[]],['vn_packages','cnPackages.vnPackages',['cn_packages']],
            ['batches','cnPackages.batches',['cn_packages']],['vn_tracking','deliveryRequests.shipments',[]],
            ['vouchers','paymentVouchers',[]],['transactions','paymentVouchers.transactions',['vouchers']],
            ['sepay','paymentVouchers.paymentIntents.webhookEvents',['vouchers']],
            ['tasks','shippingTasks',[]],['slips','shippingTasks.exportSlip',['tasks']],
            ['vn_tracking','paymentVouchers.deliveryRequest.shipments',['vouchers']],
        ];
        return $this->scope(Order::query(),'orders')->select('orders.id')->where(function(Builder $q)use($edges){
            $this->direct($q,'orders');
            foreach($edges as [$kind,$path,$required])if($this->allowed($kind,...$required))$q->orWhereHas($path,function(Builder $r)use($kind){$this->scope($r,$kind);$this->direct($r,$kind);});
            if($this->allowed('vn_tracking','tasks'))$q->orWhereHas('shippingTasks.deliveryRequests',function($delivery){
                $delivery->whereNull('order_id')->whereNull('payment_voucher_id')->whereHas('shipments',fn($shipment)=>$this->direct($shipment,'vn_tracking'));
            });
            // Bulk settlement rows are authoritative even when warehouse access is absent.
            if($this->allowed('vouchers'))foreach([
                ['vouchers','voucher',[]],['transactions','voucher.transactions',[]],
                ['sepay','voucher.paymentIntents.webhookEvents',[]],
                ['vn_tracking','voucher.deliveryRequest.shipments',[]],
            ] as [$target,$path,$required])if($this->allowed($target,...$required)){
                $rows=\App\Models\PaymentVoucherPackage::query()->select('order_id')->whereNotNull('order_id');
                $rows->whereHas($path,fn($related)=>$this->direct($related,$target));
                $q->orWhereIn('orders.id',$rows);
            }
            if($this->allowed('support')){$cases=$this->base('support');$this->direct($cases,'support');$q->orWhereIn('orders.id',$cases->select('order_id'));}
            // Settlement vouchers can cover several orders through persisted package rows.
            if($this->allowed('vouchers','cn_packages','vn_packages'))$q->orWhereHas('cnPackages.vnPackages.paymentVoucher',function($r){$this->direct($r,'vouchers');});
        });
    }

    private function query(string $kind): Builder
    {
        return $this->base($kind)->where(function(Builder $q)use($kind){
            $this->direct($q,$kind);
            // These edges work without orders.read as well (e.g. finance-only or warehouse staff).
            $edges=match($kind){
                'customers'=>[['vouchers','paymentVouchers']],
                'purchases'=>[['cn_tracking','trackings']],
                'cn_tracking'=>[['purchases','taobaoPurchaseOrders'],['cn_packages','packages']],
                'vn_tracking'=>[['tasks','deliveryRequest.shippingTask']],
                'cn_packages'=>[['batches','batches'],['cn_tracking','orderTracking']],
                'vn_packages'=>[['batches','cnBatch'],['cn_packages','cnPackage']],
                'batches'=>[['cn_packages','packages'],['vn_packages','vnPackages']],
                'vouchers'=>[['transactions','transactions'],['customers','customer']],
                'transactions'=>[['vouchers','voucher']],
                'sepay'=>[['vouchers','intent.voucher']],
                'tasks'=>[['vn_tracking','deliveryRequests.shipments'],['slips','exportSlip']],
                'slips'=>[['tasks','task'],['vn_packages','items.package']],
                'support'=>[['customers','customer'],['cn_packages','cnPackage'],['vn_packages','vnPackage']],
                default=>[],
            };
            foreach($edges as [$target,$path])if($this->allowed($target))$q->orWhereHas($path,function($r)use($target){$this->scope($r,$target);$this->direct($r,$target);});
            if(!$this->anchors)return;
            if($kind==='orders'){$q->orWhereIn('orders.id',clone $this->anchors);return;}
            if(in_array($kind,['transactions','sepay'],true) && !$this->allowed('vouchers'))return;
            if($kind==='vn_packages' && !$this->allowed('cn_packages'))return;
            if($kind==='batches' && !$this->allowed('cn_packages'))return;
            if($kind==='slips' && !$this->allowed('tasks'))return;
            foreach($this->specs[$kind][6] as $path)$q->orWhereHas($path,fn($r)=>$r->whereIn('orders.id',clone $this->anchors));
            if($kind==='cn_packages' && $this->allowed('batches'))$q->orWhereHas('batches',function($r){$this->scope($r,'batches');$this->direct($r,'batches');});
            if($kind==='support'){
                if($this->allowed('cn_packages'))$q->orWhereHas('cnPackage',fn($r)=>$r->whereIn('order_id',clone $this->anchors));
                if($this->allowed('vn_packages','cn_packages'))$q->orWhereHas('vnPackage.cnPackage',fn($r)=>$r->whereIn('order_id',clone $this->anchors));
            }
        });
    }
    private function ranking(string $kind): array
    {
        $spec=$this->specs[$kind];$table=(new $spec[2])->getTable();$parts=[];$values=[];
        if(ctype_digit($this->term)&&strlen($this->term)<=18){$parts[]="WHEN $table.id = ? THEN 0";$values[]=$this->term;}
        if($kind==='customers' && preg_match('/^[+0-9(). -]{5,}$/D',$this->term)){
            $phone=app(\App\Services\Customers\CustomerInputService::class)->sanitize(['phone'=>$this->term])['phone'];
            $parts[]="WHEN $table.phone IN (?, ?, ?) THEN 0";array_push($values,$phone,ltrim($phone,'+'),'+'.ltrim($phone,'+'));
        }
        foreach([0,1,2] as $rank)foreach($spec[4] as $col){$parts[]="WHEN $table.$col ".($rank===0?'= ?':"LIKE ? ESCAPE '!'")." THEN $rank";$values[]=$rank===0?$this->term:$this->pattern($rank===1);}
        return ['CASE '.implode(' ',$parts).' ELSE 3 END',$values];
    }

    private function projection(Builder $q,string $kind): void
    {
        $q->select(array_map(fn($c)=>$q->getModel()->getTable().'.'.$c,LookupCatalog::columns($kind)));
        $eager=[];
        $orderFields=['orders.id','orders.order_code','orders.customer_id','orders.account_manager_id','orders.status'];
        if($this->hasConsignments)$orderFields[]='orders.service_order_kind';
        $order=fn($r)=>$this->scope($r,'orders')->select($orderFields);
        if($kind==='customers'){
            $eager=['vipTier:id,name','account:id,customer_id,status'];
            if($this->allowed('orders')){$q->withCount(['orders','orders as processing_orders_count'=>fn($r)=>$r->whereNotIn('status',['completed','cancelled'])]);$eager['orders']=fn($r)=>$order($r)->latest('id')->limit(6);$eager['orders.accountManager']=fn($r)=>$r->select('id','name');}
            if($this->allowed('vouchers')){$q->withCount('paymentVouchers');$eager['paymentVouchers']=fn($r)=>$r->select('id','customer_id','voucher_code')->latest('id')->limit(6);}
            if($this->allowed('vouchers'))$q->withSum(['paymentVouchers as outstanding_vnd'=>fn($r)=>$r->whereIn('status',PaymentVoucher::ACTIVE_STATUSES)],\Illuminate\Support\Facades\DB::raw(PaymentVoucher::remainingSql()));
        }
        if($kind==='orders'){
            if($this->hasConsignments)$q->addSelect('orders.service_order_kind');
            $q->withCount('items');$eager=['accountManager:id,name','purchaseAssignment:order_id,owner_id','purchaseAssignment.owner:id,name'];
            if($this->allowed('customers'))$eager[]='customer:id,code,name';
            foreach(['cn_tracking'=>'orderTrackings','purchases'=>'taobaoPurchaseOrders','cn_packages'=>'cnPackages','tasks'=>'shippingTasks','vouchers'=>'paymentVouchers'] as $k=>$rel)if($this->allowed($k)){$q->withCount($rel);$eager[$rel]=fn($r)=>$r->select(array_map(fn($c)=>$r->getModel()->getTable().'.'.$c,LookupCatalog::columns($k)))->orderBy($r->getModel()->getTable().'.id')->limit(8);}
        }
        if($kind==='purchases'){$eager['items']=fn($r)=>$r->select('id','taobao_purchase_order_id','order_item_id','quantity')->limit(12);$eager[]='items.orderItem:id,product_name';$q->withCount('items');if($this->allowed('cn_tracking'))$eager['trackings']=fn($r)=>$r->select('order_trackings.id','order_id','tracking_number')->limit(8);}
        if($kind==='cn_tracking'){$q->withCount('trackingItems')->withSum('trackingItems','quantity');$eager['trackingItems']=fn($r)=>$r->select('id','order_tracking_id','order_item_id','quantity')->limit(12);$eager[]='trackingItems.orderItem:id,product_name';if($this->allowed('purchases'))$eager['taobaoPurchaseOrders']=fn($r)=>$r->select('taobao_purchase_orders.id','order_id','external_order_code')->limit(8);if($this->allowed('cn_packages'))$eager['packages']=fn($r)=>$r->select('id','order_tracking_id','tracking_number','warehouse_id')->limit(8);}
        if($kind==='cn_packages'){$q->withCount('packageItems')->withSum('packageItems','quantity');$eager[]='warehouse:id,name';if($this->allowed('batches'))$eager['batches']=fn($r)=>$this->scope($r,'batches')->select('cn_batches.id','batch_code','departed_at')->limit(8);if($this->allowed('orders')){$eager['packageItems']=fn($r)=>$r->select('id','cn_package_id','order_item_id','quantity')->limit(12);$eager[]='packageItems.orderItem:id,product_name';}}
        if($kind==='vn_packages'){$eager[]='receipt:id,vn_warehouse_id';$eager[]='receipt.warehouse:id,name';if($this->allowed('cn_packages'))$eager[]='cnPackage:id,order_id,tracking_number';if($this->allowed('batches'))$eager['cnBatch']=fn($r)=>$this->scope($r,'batches')->select('id','batch_code','departed_at');}
        if($kind==='batches'){$eager=['warehouse:id,name','destinationWarehouse:id,name','creator:id,name'];$q->withCount('packages');if($this->allowed('cn_packages'))$eager['packages']=fn($r)=>$r->select('cn_packages.id','order_id','tracking_number')->limit(8);}
        if($kind==='vouchers'){$q->withCount('packages');if(\Illuminate\Support\Facades\Schema::hasColumn('payment_vouchers','paid_at'))$q->addSelect('payment_vouchers.paid_at');$eager['transactions']=fn($r)=>$r->select('id','payment_voucher_id','status','received_at')->where('status','confirmed')->orderByDesc('received_at')->orderByDesc('id')->limit(1);if($this->allowed('orders')){$eager['packages']=fn($r)=>$r->select('id','payment_voucher_id','order_id')->orderBy('id')->limit(8);$eager['packages.order']=$order;}if($this->allowed('customers'))$eager[]='customer:id,code,name';}
        if($kind==='tasks'){$eager=['warehouse:id,name','deliveryStaff:id,name'];if($this->allowed('orders')){$q->withCount('orders');$eager['orders']=fn($r)=>$order($r)->orderBy('orders.id')->limit(8);}if($this->allowed('slips'))$eager[]='exportSlip:id,shipping_task_id,export_code';if($this->allowed('vn_tracking')){$q->withCount('deliveryRequests');$eager['deliveryRequests']=fn($r)=>$r->select('id','shipping_task_id','order_id','payment_voucher_id')->withCount('shipments')->orderBy('id')->limit(8);$eager['deliveryRequests.shipments']=fn($r)=>$r->select('id','delivery_request_id','tracking_number','carrier_code')->orderBy('id')->limit(8);}}
        if($kind==='slips'){$eager[]='deliveryStaff:id,name';if($this->allowed('tasks'))$eager[]='task:id,task_code,vn_warehouse_id,delivery_method';if($this->allowed('tasks'))$eager[]='task.warehouse:id,name';if($this->allowed('vn_packages')){$q->withCount('items');$eager['items']=fn($r)=>$r->select('id','export_id','vn_package_id')->orderBy('id')->limit(8);$eager['items.package']=fn($r)=>$r->select('id','tracking_number_snapshot');}}
        if($kind==='support')$eager[]='assignee:id,name';
        if($this->allowed('orders') && in_array($kind,['purchases','cn_tracking','cn_packages','vouchers','support'],true))$eager['order']=$order;
        if(in_array($kind,['transactions','sepay'],true) && $this->allowed('vouchers')){$rel=$kind==='sepay'?'intent.voucher':'voucher';$eager[$rel]=fn($r)=>$r->select('id','voucher_code','customer_id','order_id');if($this->allowed('customers'))$eager[$rel.'.customer']=fn($r)=>$r->select('id','code','name');}
        if($kind==='vn_tracking'){
            $eager[]='deliveryRequest:id,order_id,shipping_task_id,payment_voucher_id';
            if($this->allowed('vouchers'))$eager[]='deliveryRequest.paymentVoucher:id,voucher_code';
            if($this->allowed('orders'))$eager['deliveryRequest.order']=$order;
            if($this->allowed('tasks'))$eager[]='deliveryRequest.shippingTask:id,task_code';
        }
        if($kind==='purchases' && $this->allowed('cn_tracking'))$q->withCount('trackings');
        if($kind==='cn_tracking')foreach(['purchases'=>'taobaoPurchaseOrders','cn_packages'=>'packages'] as $target=>$relation)if($this->allowed($target))$q->withCount($relation);
        if($kind==='cn_packages' && $this->allowed('batches'))$q->withCount(['batches'=>fn($related)=>$this->scope($related,'batches')]);
        $q->with($eager);
    }

    private function route(string $kind,Model $r): ?string
    {
        $delivery=$r->relationLoaded('deliveryRequest')?$r->getRelation('deliveryRequest'):null;
        return match($kind){
            'customers'=>'/customers/show/'.$r->id,'orders'=>'/orders/show/'.$r->id,
            'purchases'=>$this->allowed('orders')&&$r->order_id?'/orders/show/'.$r->order_id:null,
            'cn_tracking'=>'/tracking-numbers?tracking='.$r->id.'&kind=cn',
            'cn_packages'=>'/china-warehouse?package='.$r->id,'vn_packages'=>'/vietnam-warehouse?package='.$r->id,
            'batches'=>'/cn-batches?batch='.$r->id,'vouchers'=>'/payment-vouchers/'.$r->id,
            'transactions'=>$this->allowed('vouchers')&&$r->payment_voucher_id?'/payment-vouchers/'.$r->payment_voucher_id:null,
            'sepay'=>'/sepay-reconciliation?event='.$r->id,
            'tasks'=>'/shipping/tasks/'.$r->id,'slips'=>'/shipping/slips/'.$r->id,
            'vn_tracking'=>$delivery?->shipping_task_id&&$this->allowed('tasks')?'/shipping/tasks/'.$delivery->shipping_task_id:($delivery?->order_id&&$this->allowed('orders')?'/orders/show/'.$delivery->order_id:($delivery?->payment_voucher_id&&$this->allowed('vouchers')?'/payment-vouchers/'.$delivery->payment_voucher_id:null)),
            'support'=>(\App\Services\Support\CaseModuleService::incident($r)?'/incident-management':'/customer-support').'?case='.$r->id,
        };
    }
    private function money(mixed $v,string $unit='VND'): string {return $v===null?'Chưa xác định':number_format((float)$v,$unit==='CNY'?2:0,',','.').' '.$unit;}
    private function present(string $kind,Model $r): array
    {
        $spec=$this->specs[$kind];$fields=[];$links=[];$truncated=false;
        $field=function(string $label,mixed $v)use(&$fields){if(is_string($v) and in_array($label,['Nguồn tạo','Phương thức','Loại phiếu','Phương thức nhận','Giao nhận','Đối soát','Loại giao dịch'],true))$v=['customer_portal'=>'Customer Web','admin_portal'=>'Admin','staff_extension'=>'Staff Extension','bank_transfer'=>'Chuyển khoản','deposit'=>'Đặt cọc','shipping'=>'Thanh toán vận chuyển','settlement'=>'Quyết toán','road'=>'Đường bộ','air'=>'Đường hàng không','door_delivery'=>'Giao tận nơi','warehouse_pickup'=>'Nhận tại kho','inspected'=>'Đã kiểm tra','processed'=>'Đã xử lý','reconciliation_needed'=>'Cần đối soát','in'=>'Tiền vào','out'=>'Tiền ra'][$v]??$v;if($v instanceof \DateTimeInterface)$v=\DateTimeImmutable::createFromInterface($v)->setTimezone(new \DateTimeZone('Asia/Bangkok'))->format('d/m/Y H:i');$fields[]=['label'=>$label,'value'=>$v===null||$v===''?'Chưa phát sinh':(string)$v];};
        $link=function(string $k,?Model $m)use(&$links){if(!$m || !$this->allowed($k))return;$s=$this->specs[$k];$route=$this->route($k,$m);if($route)$links[$k.':'.$m->id]=['kind'=>$k,'code'=>(string)($m->{$s[5]}??$m->id),'route'=>$route];};
        $rel=function(string $name)use($r){return $r->relationLoaded($name)?$r->getRelation($name):null;};
        $field('ID',$r->id);$field('Ngày tạo',$r->created_at);
        $code=(string)($r->{$spec[5]}??$r->id);$title=$spec[0];
        if($kind==='customers'){$title=$r->name;$field('Họ tên',$r->name);$field('Điện thoại',$r->phone);$field('Email',$r->email);$field('Hạng VIP',$r->vipTier?->name);$field('Trạng thái tài khoản',$r->account?->status);if($this->allowed('orders')){$field('Tổng số đơn',$r->orders_count);$field('Đơn đang xử lý',$r->processing_orders_count);foreach($r->orders as $o)$link('orders',$o);$truncated=$r->orders_count>6;}if($this->allowed('orders')){$names=$r->orders->map(fn($o)=>$o->accountManager?->name)->filter()->unique()->implode(', ');$field('Phụ trách các đơn hiển thị',$names);}
            if($this->allowed('vouchers')){$field('Còn theo phiếu đang xử lý',$this->money($r->outstanding_vnd??0));foreach($r->paymentVouchers as $v)$link('vouchers',$v);$truncated=$truncated||$r->payment_vouchers_count>6;}}
        if($kind==='orders'){$field('Nguồn tạo',$r->creation_source);$field('Nhân viên phụ trách',$r->accountManager?->name);if($r->service_order_kind==='consignment')$field('Loại đơn','Ký gửi');else $field('Nhân viên mua phụ trách',$r->purchaseAssignment?->owner?->name);$field('Số dòng sản phẩm',$r->items_count);if($this->allowed('customers')){$field('Khách hàng',$r->customer?->name);$link('customers',$r->customer);}if($r->service_order_kind==='consignment'){
                foreach(app(\App\Services\Orders\ConsignmentDeclarationItems::class)->totals($r) as $total)$field('Giá trị khai báo '.$total->currency,$total->amount);
            }elseif($this->allowed('vouchers')){$field('Tiền hàng CNY',$this->money($r->product_total_cny,'CNY'));$field('Tiền hàng quy đổi',$this->money($r->product_total_vnd));}foreach(['orderTrackings'=>'cn_tracking','taobaoPurchaseOrders'=>'purchases','cnPackages'=>'cn_packages','shippingTasks'=>'tasks','paymentVouchers'=>'vouchers'] as $name=>$k)if($rel($name))foreach($rel($name) as $m)$link($k,$m);}
        if($kind==='purchases'){$field('Nền tảng',$r->platform);$field('Shop',$r->shop_name);$field('Nhân viên mua (ID)',$r->created_by);$field('Ngày mua',$r->purchased_at);$field('Số dòng phân bổ',$r->items_count);foreach($r->items as $line)$field('Sản phẩm · SL '.$line->quantity,$line->orderItem?->product_name);if($rel('trackings'))foreach($r->trackings as $m)$link('cn_tracking',$m);$truncated=$r->items_count>12;}
        if($kind==='cn_tracking'){$title=$rel('order')?->service_order_kind==='consignment'?'Vận đơn ký gửi':'Vận đơn nội địa Trung Quốc';$link('orders',$rel('order'));$field('Đơn vị vận chuyển',$r->carrier);$field('Ngày gửi',$r->dispatched_at?->format('d/m/Y'));$field('Số lượng phân bổ',$r->tracking_items_sum_quantity??0);foreach($r->trackingItems as $line)$field('Phân bổ · SL '.$line->quantity,$line->orderItem?->product_name);foreach(['taobaoPurchaseOrders'=>'purchases','packages'=>'cn_packages'] as $name=>$k)if($rel($name))foreach($rel($name) as $m)$link($k,$m);$truncated=$r->tracking_items_count>12;}
        if($kind==='vn_tracking'){$title='Giao hàng Việt Nam · '.strtoupper($r->carrier_code??'');$field('Đơn vị vận chuyển',$r->carrier_code);$field('Mã hãng vận chuyển',$r->carrier_order_id);$link('orders',$r->deliveryRequest?->relationLoaded('order')?$r->deliveryRequest->order:null);$link('tasks',$r->deliveryRequest?->relationLoaded('shippingTask')?$r->deliveryRequest->shippingTask:null);$link('vouchers',$r->deliveryRequest?->relationLoaded('paymentVoucher')?$r->deliveryRequest->paymentVoucher:null);}
        if($kind==='cn_packages'){$code='Kiện TQ #'.$r->id;$field('Vận đơn TQ',$r->tracking_number);$field('Kho TQ ghi nhận',$r->warehouse?->name);$field('Khối lượng (kg)',$r->weight);$field('Kích thước (cm)',implode(' × ',array_map(fn($v)=>$v??'?',[$r->actual_length,$r->actual_width,$r->actual_height])));$field('Nhập kho',$r->received_at);$field('Số lượng phân bổ',$r->package_items_sum_quantity??0);if($rel('batches'))foreach($r->batches as $m){$link('batches',$m);$field('Xuất theo lô '.$m->batch_code,$m->departed_at);}if($rel('packageItems'))foreach($r->packageItems as $line)$field('Sản phẩm · SL '.$line->quantity,$line->orderItem?->product_name);$truncated=$r->package_items_count>12;}
        if($kind==='vn_packages'){$code='Kiện VN #'.$r->id;$field('Vận đơn gốc',$r->tracking_number_snapshot);$field('Kho VN ghi nhận',$r->receipt?->warehouse?->name);$field('Khối lượng (kg)',$r->actual_weight);$field('Kích thước (cm)',implode(' × ',array_map(fn($v)=>$v??'?',[$r->actual_length,$r->actual_width,$r->actual_height])));$field('Nhập kho',$r->received_at);$field('Giao nhận',$r->delivery_status);$link('cn_packages',$rel('cnPackage'));$link('batches',$rel('cnBatch'));}
        if($kind==='batches'){$field('Kho xuất',$r->warehouse?->name);$field('Kho nhận',$r->destinationWarehouse?->name??$r->destination_warehouse_name);$field('Phương thức',$r->shipping_type);$field('Số kiện',$r->packages_count);$field('Xuất lô',$r->departed_at);$field('Tiếp nhận',$r->arrived_at);$field('Nhân viên tạo',$r->creator?->name);if($rel('packages'))foreach($r->packages as $m)$link('cn_packages',$m);$truncated=$r->packages_count>8;}
        if($kind==='vouchers'){$field('Loại phiếu',$r->voucher_type);$field('Tổng tiền gốc',$this->money($r->total_amount));$field('Đã thanh toán gốc',$this->money($r->paid_amount));$field('Còn theo phiếu',$this->money($r->remaining_amount));$field('Ngày thanh toán',$r->paid_at);if($r->financial_version&&is_array($r->financial_position))foreach(['net_payable_vnd'=>'Nghĩa vụ sau điều chỉnh','net_paid_vnd'=>'Đã trả sau điều chỉnh'] as $key=>$label)if(array_key_exists($key,$r->financial_position))$field($label,$this->money($r->financial_position[$key]));if($this->allowed('customers'))$link('customers',$r->customer);if($rel('packages'))foreach($r->packages as $m)$link('orders',$m->order);}
        if($kind==='transactions'){$field('Phương thức',$r->payment_method);$field('Số tiền',$this->money($r->amount));$field('Nguồn xác nhận',$r->provider);$field('Thời điểm',$r->received_at);if($rel('voucher')){$link('vouchers',$r->voucher);$link('customers',$r->voucher?->relationLoaded('customer')?$r->voucher->customer:null);}}
        if($kind==='sepay'){$field('Loại giao dịch',$r->transfer_type);$field('Số tiền',$this->money($r->amount_vnd));$field('Đối soát',$r->status);$field('Thời điểm',$r->occurred_at);if($rel('intent')){$voucher=$r->intent->relationLoaded('voucher')?$r->intent->voucher:null;$link('vouchers',$voucher);$link('customers',$voucher?->relationLoaded('customer')?$voucher->customer:null);}}
        if($kind==='tasks'){$field('Kho xuất',$r->warehouse?->name);$field('Nhân viên giao',$r->deliveryStaff?->name);$field('Phương thức nhận',$r->delivery_method);$field('Hãng vận chuyển',$r->carrier_name);$field('Lịch giao',$r->scheduled_delivery_date?->format('d/m/Y'));if($rel('orders'))foreach($r->orders as $m)$link('orders',$m);$link('slips',$rel('exportSlip'));if($rel('deliveryRequests'))foreach($r->deliveryRequests as $d)foreach($d->shipments as $m){$m->setRelation('deliveryRequest',$d);$link('vn_tracking',$m);}}
        if($kind==='slips'){$field('Nhân viên giao',$r->deliveryStaff?->name);$field('Lịch giao',$r->scheduled_delivery_date?->format('d/m/Y'));if($rel('task')){$field('Kho xuất',$r->task?->warehouse?->name);$field('Phương thức nhận',$r->task?->delivery_method);$link('tasks',$r->task);}if($rel('items'))foreach($r->items as $line)$link('vn_packages',$line->package);}
        if($kind==='support'){$title=$r->title;$field('Loại hồ sơ',$r->type);$field('Mức ưu tiên',$r->priority);$field('Nhân viên phụ trách',$r->assignee?->name);}
        if($rel('order'))$link('orders',$r->order);
        foreach(['orderTrackings'=>8,'taobaoPurchaseOrders'=>8,'cnPackages'=>8,'shippingTasks'=>8,'paymentVouchers'=>8,'orders'=>8,'trackings'=>8,'batches'=>8,'deliveryRequests'=>8,'items'=>($kind==='slips'?8:12),'packages'=>8] as $name=>$limit){$attribute=\Illuminate\Support\Str::snake($name).'_count';if(array_key_exists($attribute,$r->getAttributes()) && (int)$r->getAttribute($attribute)>$limit)$truncated=true;}
        if($kind==='tasks'&&$rel('deliveryRequests'))foreach($r->deliveryRequests as $delivery)if($delivery->shipments_count>8)$truncated=true;
        $targets=match($kind){'customers'=>['orders','vouchers'],'orders'=>['customers','cn_packages','tasks','vouchers'],'purchases','cn_tracking'=>['orders','cn_packages'],'cn_packages'=>['orders','batches'],'vn_packages'=>['cn_packages','batches'],'batches'=>['cn_packages'],'vouchers'=>['orders','customers'],'transactions','sepay'=>['vouchers'],'vn_tracking'=>['orders','tasks','vouchers'],'tasks'=>['orders','slips','vn_tracking'],'slips'=>['tasks','vn_packages'],'support'=>['orders'],default=>[]};
        $relationState=$links?'available':(array_filter($targets,fn($target)=>$this->allowed($target))?'none':'restricted');
        $rank=(int)$r->lookup_rank;
        return ['key'=>$kind.':'.$r->id,'kind'=>$kind,'code'=>$code,'title'=>$title,'status'=>$r->status??$r->inspection_status,'match'=>['exact','prefix','partial','related'][$rank]??'related','route'=>$this->route($kind,$r),'fields'=>$fields,'links'=>array_values($links),'links_truncated'=>$truncated,'relation_state'=>$relationState];
    }
}
