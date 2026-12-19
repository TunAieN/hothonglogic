<?php

namespace App\Http\Controllers;

use App\Exceptions\TaobaoPurchaseValidationException;
use App\Models\AuditLog;
use App\Models\ChinaPurchaseEvidence;
use App\Models\Order;
use App\Models\PaymentVoucherPackage;
use App\Models\TaobaoPurchaseOrder;
use App\Services\Auth\PermissionService;
use App\Services\Orders\ChinaPurchaseShipping;
use App\Services\Orders\TaobaoPurchaseOrderService;
use App\Support\BusinessWriteGuard;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class ChinaPurchaseEvidenceController extends Controller
{
    private const IMAGE = 'required|file|image|mimetypes:image/jpeg,image/png,image/webp|max:10240|dimensions:max_width=4096,max_height=4096';

    public function __construct(private readonly PermissionService $permissions) {}

    public function shopSources(Request $request, int $order, \App\Services\Orders\AutomaticShopSource $resolver)
    {
        abort_unless($this->permissions->allows($request->user('api'), 'orders.update'), 403);
        $input=$request->validate(['item_ids'=>'required|array|min:1|max:100','item_ids.*'=>'required|integer|distinct|min:1','refresh'=>'sometimes|boolean','extension_sources'=>'sometimes|array|max:2','extension_sources.*.item_id'=>'required|integer','extension_sources.*.shop_source'=>'required|array:platform,product_id,product_url,source_url,shop_id,shop_url,shop_url_original,shop_name,shop_id_observed,seller_id,collected_at,collection_source,verification_status','extension_sources.*.shop_source.*'=>'nullable|string|max:4000']);
        $owned=Order::query()->findOrFail($order);
        $items=$owned->items()->whereIn('id',$input['item_ids'])->orderBy('id')->get();
        abort_unless($items->count()===count($input['item_ids']),422,'Sản phẩm không thuộc đơn hàng đang đồng bộ.');
        $profiles=[];
        foreach($input['extension_sources']??[] as $source){
            abort_unless(in_array((int)$source['item_id'],array_map('intval',$input['item_ids']),true),422,'Nguồn Extension không thuộc SKU đang đồng bộ.');
            $profiles[(string)$source['item_id']]=$source['shop_source'];
        }
        return response()->json($resolver->resolve($items->all(),(bool)($input['refresh']??false),$profiles));
    }

    public function verifyShop(Request $request, int $order, \App\Services\Orders\PurchaseShopVerification $verification)
    {
        abort_unless($this->permissions->allows($request->user('api'), 'orders.update'), 403);
        $input = $request->validate(['item_ids'=>'required|array|min:1|max:100', 'item_ids.*'=>'required|integer|distinct|min:1', 'shop_url'=>'nullable|string|max:4000']);
        $owned = Order::query()->findOrFail($order);
        $sources = $owned->items()->whereIn('id', $input['item_ids'])->orderBy('id')->get();
        abort_unless($sources->count() === count($input['item_ids']), 422, 'Sản phẩm không thuộc đơn hàng đang kiểm tra.');
        return response()->json($verification->check($sources->all(), $input['shop_url'] ?? null));
    }

    public function submit(Request $request, int $order, TaobaoPurchaseOrderService $workflow, ChinaPurchaseShipping $shipping)
    {
        $this->staff($request, 'orders.update');
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $form = $request->validate(['request_id' => 'required|uuid', 'confirm' => 'required|boolean', 'confirm_purchase_code' => 'nullable|string|max:191', 'purchases_json' => 'required|json']);
        $purchases = json_decode($form['purchases_json'], true);
        abort_unless(is_array($purchases) && array_is_list($purchases), 422, 'Danh sách đơn mua không hợp lệ.');
        $files = $request->file('images', []);
        Validator::make(['purchases' => $purchases, 'images' => $files], [
            'purchases' => 'required|array',
            'purchases.*.id' => 'nullable|integer|min:1',
            'purchases.*.external_order_code' => 'required|string|max:191',
            'purchases.*.platform' => 'nullable|in:taobao,1688',
            'purchases.*.shop_id' => 'nullable|string|max:191',
            'purchases.*.shop_name' => 'nullable|string|max:255',
            'purchases.*.purchased_at' => 'nullable|date_format:Y-m-d H:i:s',
            'purchases.*.note' => 'nullable|string',
            'purchases.*.shop_exception_reason' => 'nullable|string',
            'purchases.*.items' => 'required|array',
            'purchases.*.items.*.order_item_id' => 'required|integer|min:1',
            'purchases.*.items.*.quantity' => 'required|integer|min:1',
            'purchases.*.shipping' => 'sometimes|array:status,amount_cny,refund_cny,reason,version',
            'purchases.*.shipping.status' => 'required_with:purchases.*.shipping|in:pending,free,confirmed',
            'purchases.*.shipping.amount_cny' => 'nullable|string|max:13',
            'purchases.*.shipping.refund_cny' => 'nullable|string|max:13',
            'purchases.*.shipping.reason' => 'required_with:purchases.*.shipping|string|max:500',
            'purchases.*.shipping.version' => 'nullable|string|size:64',
            'purchases.*.evidence_types' => 'present|array|max:12',
            'purchases.*.evidence_types.*' => 'required|in:purchase_confirmation,shipping_fee,payment_confirmation,tracking',
            'images' => 'array',
            'images.*' => 'array|max:12',
            'images.*.*' => self::IMAGE,
        ], ['images.*.*' => 'Ảnh minh chứng phải là JPG, PNG hoặc WebP, tối đa 10 MB và 4096 × 4096 px.'])->validate();
        $hashes = [];
        abort_if(array_diff_key($files, $purchases) !== [], 422, 'Ảnh minh chứng không khớp đơn mua.');
        foreach ($purchases as $index => $purchase) {
            $rowFiles = $files[$index] ?? [];
            abort_unless(array_keys($rowFiles) === array_keys($purchase['evidence_types']), 422, 'Danh sách ảnh chưa được tải đầy đủ. Hãy thử lại hoặc giảm số ảnh trong lần gửi này.');
            foreach ($rowFiles as $file) {
                $hashes[] = [$file->getClientOriginalName(), hash_file('sha256', $file->getRealPath())];
            }
        }
        $confirm = (bool) $form['confirm'];
        $targetCode = $form['confirm_purchase_code'] ?? null;
        $signatureData = [$purchases, $confirm, $hashes];
        if ($targetCode !== null) $signatureData[] = $targetCode;
        $signature = hash('sha256', json_encode($signatureData, JSON_THROW_ON_ERROR));
        $actor = (int) $request->user('api')->id;
        $storedPaths = [];
        try {
            $progress = DB::transaction(function () use ($request, $order, $workflow, $shipping, $form, $purchases, $files, $signature, $actor, $confirm, $targetCode, &$storedPaths) {
                $model = Order::query()->lockForUpdate()->findOrFail($order);
                $receipt = AuditLog::query()->where('action', 'taobao_purchase_form_submitted')
                    ->where('entity_type', Order::class)->where('entity_id', (string) $order)->where('user_id', $actor)
                    ->where('after_data->request_id', $form['request_id'])->latest('id')->first();
                if ($receipt) {
                    abort_unless(hash_equals($receipt->after_data['signature'], $signature), 409, 'Mã gửi này đã được dùng cho dữ liệu khác. Hãy tải lại đơn mua.');

                    return $workflow->progress($order);
                }
                $result = $workflow->save($order, ['purchases' => $purchases, 'confirm_purchase_code' => $targetCode], $actor, $confirm,
                    function (TaobaoPurchaseOrder $purchase, int $index) use ($request, $shipping, $purchases, $files, &$storedPaths) {
                        $row = $purchases[$index];
                        if (isset($row['shipping'])) {
                            $this->applyShipping($request, $purchase, $shipping, $row['shipping']);
                        }
                        foreach ($files[$index] ?? [] as $fileIndex => $file) {
                            $this->recordEvidence($request, $purchase, $file, $row['evidence_types'][$fileIndex], $storedPaths);
                        }
                    });
                $this->audit($request, $model->refresh(), 'taobao_purchase_form_submitted', null, extra: [
                    'request_id' => $form['request_id'], 'signature' => $signature,
                ]);

                return $result;
            });
        } catch (\Throwable $exception) {
            $this->discardUncommittedFiles($storedPaths);
            if ($exception instanceof TaobaoPurchaseValidationException) {
                abort(422, $exception->getMessage());
            }
            throw $exception;
        }
        foreach ($progress['purchases'] as $i => $purchase) {
            $progress['purchases'][$i] = [
                ...$purchase->only(['platform', 'external_order_code', 'shop_id', 'shop_name', 'note', 'shop_exception_reason', 'status',
                    'china_shipping_status', 'china_shipping_cny', 'china_shipping_refund_cny', 'china_shipping_version', 'evidence_count']),
                'id' => (string) $purchase->id,
                'purchased_at' => $purchase->purchased_at?->toDateTimeString(),
                'items' => $purchase->items->map(fn ($line) => ['id' => (string) $line->id, 'order_item_id' => (string) $line->order_item_id, 'quantity' => (int) $line->quantity]),
                'trackings' => $purchase->trackings->map(fn ($line) => ['id' => (string) $line->id, 'tracking_number' => $line->tracking_number]),
            ];
        }

        return response()->json($progress);
    }

    public function show(Request $request, int $purchase, ChinaPurchaseShipping $shipping)
    {
        $this->staff($request, 'orders.read');
        $model = TaobaoPurchaseOrder::query()->with('items.orderItem')->findOrFail($purchase);
        $data = $model->only(['id', 'status', 'china_shipping_status', 'china_shipping_cny', 'china_shipping_rate',
            'china_shipping_vnd', 'china_shipping_refund_cny', 'china_shipping_voucher_id']);

        return response()->json([...$data, ...$shipping->purchaseCost($model),
            'shipping_version' => ChinaPurchaseShipping::version($model),
            'can_withdraw_evidence' => $this->permissions->allows($request->user('api'), 'orders.update'),
            'evidence' => $model->evidence()->orderBy('id')->get()->map(fn (ChinaPurchaseEvidence $row) => $this->adminEvidence($row))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function shipping(Request $request, int $purchase, ChinaPurchaseShipping $shipping)
    {
        $this->staff($request, 'orders.update');
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $data = $request->validate([
            'status' => 'required|in:pending,free,confirmed', 'amount_cny' => 'nullable|string|max:13',
            'refund_cny' => 'nullable|string|max:13', 'reason' => 'required|string|max:500',
            'version' => 'required|string|size:64',
        ]);

        return $this->write($purchase, function (TaobaoPurchaseOrder $model) use ($request, $shipping, $data) {
            $this->applyShipping($request, $model, $shipping, $data);

            return response()->json(['saved' => true]);
        });
    }

    private function applyShipping(Request $request, TaobaoPurchaseOrder $model, ChinaPurchaseShipping $shipping, array $data): void
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        if (isset($data['version'])) {
            abort_unless(hash_equals(ChinaPurchaseShipping::version($model), $data['version']),
                409, 'Phí vừa được cập nhật. Hãy mở lại dữ liệu đã lưu trước khi sửa phí.');
        } else {
            abort_unless($model->wasRecentlyCreated, 409, 'Thiếu phiên bản phí của đơn mua đã lưu.');
        }
        if ($model->china_shipping_status === null) {
            abort_if(PaymentVoucherPackage::query()->where('order_id', $model->order_id)->exists(),
                409, 'Đơn đã có phiếu thanh toán. Không thể bổ sung phí vào dữ liệu lịch sử.');
        }
        $before = $model->getAttributes();
        $shipping->apply($model, $data['status'], $data['amount_cny'] ?? null, $data['refund_cny'] ?? null);
        $model->china_shipping_confirmed_by = $data['status'] === 'pending' ? null : ($model->china_shipping_confirmed_by ?? $request->user('api')->id);
        $model->save();
        $this->audit($request, $model, 'china_shipping_changed', $data['reason'], $before);
    }

    public function upload(Request $request, int $purchase)
    {
        $this->staff($request, 'orders.update');
        $data = $request->validate(['image' => self::IMAGE, 'evidence_type' => 'required|in:purchase_confirmation,shipping_fee,payment_confirmation,tracking']);

        $paths = [];
        try {
            $evidence = $this->write($purchase, function (TaobaoPurchaseOrder $model) use ($request, $data, &$paths) {
                return $this->recordEvidence($request, $model, $data['image'], $data['evidence_type'], $paths);
            });
        } catch (\Throwable $exception) {
            $this->discardUncommittedFiles($paths);
            throw $exception;
        }

        return response()->json($this->adminEvidence($evidence), 201);
    }

    private function recordEvidence(Request $request, TaobaoPurchaseOrder $model, UploadedFile $file, string $type, array &$paths): ChinaPurchaseEvidence
    {
        abort_if($model->evidence()->count() >= 12, 422, 'Mỗi đơn mua được lưu tối đa 12 ảnh.');
        $path = $this->store($file);
        $paths[] = $path;
        $customerPath = $this->storeCustomerCopy($file, $paths);
        $evidence = $model->evidence()->create([
            'original_path' => $path, 'uploaded_by' => $request->user('api')->id,
            'published_path' => $customerPath, 'published_at' => now(),
            'original_filename' => mb_substr($file->getClientOriginalName(), 0, 255),
            'evidence_type' => $type, 'mime_type' => $file->getMimeType(), 'file_size' => $file->getSize(),
        ]);
        $this->audit($request, $evidence, 'china_purchase_evidence_uploaded', null);

        return $evidence;
    }

    public function withdraw(Request $request, int $purchase, int $evidence)
    {
        $this->staff($request, 'orders.update');
        $data = $request->validate(['reason' => 'required|string|max:500']);

        return $this->write($purchase, function (TaobaoPurchaseOrder $model) use ($request, $evidence, $data) {
            $row = $model->evidence()->published()->findOrFail($evidence);
            $before = $row->getAttributes();
            $row->update(['published_path' => null, 'published_at' => null, 'reviewed_by' => $request->user('api')->id]);
            $this->audit($request, $row, 'china_purchase_evidence_withdraw', $data['reason'], $before);

            return response()->json($this->adminEvidence($row));
        });
    }

    public function original(Request $request, int $purchase, int $evidence)
    {
        $this->staff($request, 'orders.read');
        $row = TaobaoPurchaseOrder::query()->findOrFail($purchase)->evidence()->findOrFail($evidence);
        if ($request->boolean('thumbnail')) {
            $disk = Storage::disk('local');
            abort_unless($disk->exists($row->original_path), 404);
            $source = @imagecreatefromstring($disk->get($row->original_path) ?? '');
            abort_unless($source !== false, 404);
            $thumbnail = imagescale($source, min(160, imagesx($source)));
            abort_unless($thumbnail !== false, 503);

            return response()->stream(fn () => imagewebp($thumbnail, null, 75), 200, $this->imageHeaders('image/webp'));
        }

        return $this->image($row->original_path);
    }

    public function customerImage(Request $request, int $order, int $evidence)
    {
        abort_unless(ChinaPurchaseShipping::available(), 404);
        $owned = Order::query()->where('customer_id', $request->user('customer')->customer_id)->findOrFail($order);
        $row = ChinaPurchaseEvidence::query()->published()->whereIn('taobao_purchase_order_id',
            $owned->taobaoPurchaseOrders()->whereIn('status', ['recorded', 'confirmed'])->select('id'))->findOrFail($evidence);

        return $this->image($row->published_path);
    }

    private function write(int $purchase, callable $callback)
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $orderId = TaobaoPurchaseOrder::query()->findOrFail($purchase)->order_id;

        return DB::transaction(function () use ($orderId, $purchase, $callback) {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            app(\App\Services\Support\WalletCancellationWorkflow::class)->assertPurchaseAllowed($order);

            return $callback(TaobaoPurchaseOrder::query()->where('order_id', $orderId)->lockForUpdate()->findOrFail($purchase));
        });
    }

    private function staff(Request $request, string $permission): void
    {
        abort_unless($this->permissions->allows($request->user('api'), $permission), 403);
        abort_unless(ChinaPurchaseShipping::available(), 404, 'Chưa triển khai lưu phí và ảnh minh chứng.');
    }

    private function store(UploadedFile $file): string
    {
        $path = Storage::disk('local')->putFile('private/china-purchase-evidence', $file);
        abort_unless($path, 503, 'Không lưu được ảnh minh chứng.');

        return $path;
    }

    private function adminEvidence(ChinaPurchaseEvidence $row): array
    {
        return [...$row->toArray(), 'withdrawn' => $row->isWithdrawn()];
    }

    private function discardUncommittedFiles(array $paths): void
    {
        if ($paths === []) {
            return;
        }
        try {
            $referenced = ChinaPurchaseEvidence::query()
                ->whereIn('original_path', $paths)->orWhereIn('published_path', $paths)
                ->get(['original_path', 'published_path'])
                ->flatMap(fn (ChinaPurchaseEvidence $row) => [$row->original_path, $row->published_path])->all();
            Storage::disk('local')->delete(array_values(array_diff($paths, $referenced)));
        } catch (\Throwable $cleanupError) {
            report($cleanupError);
        }
    }

    private function storeCustomerCopy(UploadedFile $file, array &$paths): string
    {
        $size = getimagesize($file->getRealPath());
        abort_unless($size && $size[0] <= 4096 && $size[1] <= 4096, 422, 'Ảnh minh chứng phải có kích thước không quá 4096 × 4096 px.');
        $image = @imagecreatefromstring(file_get_contents($file->getRealPath()));
        abort_unless($image !== false, 422, 'Không đọc được nội dung ảnh minh chứng.');
        if (! imageistruecolor($image)) {
            abort_unless(imagepalettetotruecolor($image), 503, 'Không thể xử lý bản ảnh dành cho khách.');
        }
        $temp = tmpfile();
        abort_unless($temp !== false, 503, 'Không thể chuẩn bị bản ảnh dành cho khách.');
        try {
            // Re-encode pixels to strip file metadata. This does not redact visible content.
            abort_unless(imagewebp($image, $temp, 90) && ftell($temp) > 0, 503, 'Không thể xử lý bản ảnh dành cho khách.');
            rewind($temp);
            $path = 'private/china-purchase-evidence/'.Str::uuid().'.webp';
            $paths[] = $path;
            abort_unless(Storage::disk('local')->put($path, $temp), 503, 'Không lưu được bản ảnh dành cho khách.');

            return $path;
        } finally {
            if (is_resource($temp)) {
                fclose($temp);
            }
        }
    }

    private function image(string $path)
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);
        $mime = $disk->mimeType($path);
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true), 404);

        return $disk->response($path, null, $this->imageHeaders($mime));
    }

    private function imageHeaders(string $mime): array
    {
        return [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }

    private function audit(Request $request, $entity, string $action, ?string $reason, ?array $before = null, array $extra = []): void
    {
        AuditLog::create([
            'user_id' => $request->user('api')->id, 'action' => $action, 'entity_type' => $entity::class,
            'entity_id' => (string) $entity->getKey(), 'before_data' => $before,
            'after_data' => [...$entity->getAttributes(), 'reason' => $reason, ...$extra],
            'ip' => $request->ip(), 'user_agent' => $request->userAgent(), 'created_at' => now(),
        ]);
    }
}
