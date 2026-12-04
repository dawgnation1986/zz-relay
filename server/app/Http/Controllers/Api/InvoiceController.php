<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InvoiceProfile;
use App\Models\InvoiceRequest;
use App\Models\PaymentOrder;
use App\Services\InvoiceReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class InvoiceController extends Controller
{
    public function profiles(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user');

        return response()->json([
            'data' => InvoiceProfile::query()
                ->where('user_id', $user->id)
                ->orderByDesc('is_default')
                ->latest('id')
                ->get()
                ->map->toApiArray(),
        ]);
    }

    public function storeProfile(Request $request): JsonResponse
    {
        $data = $this->validatedProfile($request);
        $user = $request->attributes->get('auth_user');

        if (! empty($data['is_default'])) {
            InvoiceProfile::query()->where('user_id', $user->id)->update(['is_default' => false]);
        }

        $profile = InvoiceProfile::query()->create(array_merge($data, ['user_id' => $user->id]));

        return response()->json(['data' => $profile->toApiArray(), 'message' => '发票抬头已保存'], 201);
    }

    public function updateProfile(Request $request, InvoiceProfile $profile): JsonResponse
    {
        $this->ensureOwner($request, $profile);
        $data = $this->validatedProfile($request);

        if (! empty($data['is_default'])) {
            InvoiceProfile::query()
                ->where('user_id', $profile->user_id)
                ->where('id', '!=', $profile->id)
                ->update(['is_default' => false]);
        }

        $profile->update($data);

        return response()->json(['data' => $profile->fresh()->toApiArray(), 'message' => '发票抬头已更新']);
    }

    public function destroyProfile(Request $request, InvoiceProfile $profile): JsonResponse
    {
        $this->ensureOwner($request, $profile);
        $profile->delete();

        return response()->json(['message' => '发票抬头已删除']);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user');

        $profiles = InvoiceProfile::query()
            ->where('user_id', $user->id)
            ->orderByDesc('is_default')
            ->latest('id')
            ->get()
            ->map->toApiArray();

        $requests = InvoiceRequest::query()
            ->with('order')
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(100)
            ->get()
            ->map->toApiArray();

        $orders = PaymentOrder::query()
            ->where('user_id', $user->id)
            ->where('status', 'delivered')
            ->whereDoesntHave('invoiceRequests', fn ($q) => $q->whereIn('status', ['pending', 'issued']))
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(fn (PaymentOrder $order) => [
                'id' => $order->id,
                'order_no' => $order->order_no,
                'amount' => (float) $order->amount,
                'currency' => $order->currency ?: 'CNY',
                'pay_amount' => (float) ($order->pay_amount ?: $order->amount),
                'quota' => $order->quota,
                'created_at' => $order->created_at?->toDateTimeString(),
                'paid_at' => $order->paid_at?->toDateTimeString(),
            ]);

        return response()->json([
            'data' => [
                'profiles' => $profiles,
                'requests' => $requests,
                'eligible_orders' => $orders,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order_id' => ['required', 'integer'],
            'profile_id' => ['nullable', 'integer'],
            'title' => ['nullable', 'string', 'max:120'],
            'tax_no' => ['nullable', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:120'],
            'type' => ['nullable', Rule::in(['personal', 'company'])],
        ]);

        $user = $request->attributes->get('auth_user');
        $order = PaymentOrder::query()->where('user_id', $user->id)->findOrFail($data['order_id']);

        if ($order->status !== 'delivered') {
            return response()->json(['message' => '只有已到账的充值订单可以申请发票'], 422);
        }

        $exists = InvoiceRequest::query()
            ->where('payment_order_id', $order->id)
            ->whereIn('status', ['pending', 'issued'])
            ->exists();
        if ($exists) {
            return response()->json(['message' => '该订单已经申请过发票'], 422);
        }

        $profile = null;
        if (! empty($data['profile_id'])) {
            $profile = InvoiceProfile::query()
                ->where('user_id', $user->id)
                ->findOrFail($data['profile_id']);
        }

        $title = trim((string) ($data['title'] ?? ($profile?->title ?? '')));
        if ($title === '') {
            return response()->json(['message' => '请填写发票抬头'], 422);
        }

        $invoice = InvoiceRequest::query()->create([
            'user_id' => $user->id,
            'payment_order_id' => $order->id,
            'invoice_profile_id' => $profile?->id,
            'type' => $data['type'] ?? ($profile?->type ?? 'company'),
            'title' => $title,
            'tax_no' => $data['tax_no'] ?? $profile?->tax_no,
            'email' => $data['email'] ?? $profile?->email,
            'amount' => (float) ($order->pay_amount ?: $order->amount),
            'status' => 'pending',
        ]);

        return response()->json(['data' => $invoice->load('order')->toApiArray(), 'message' => '发票申请已提交'], 201);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $query = InvoiceRequest::query()->with(['user', 'order'])->latest('id');

        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('status', $status);
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('invoice_no', 'like', "%{$search}%")
                    ->orWhereHas('order', fn ($o) => $o->where('order_no', 'like', "%{$search}%"))
                    ->orWhereHas('user', fn ($u) => $u->where('username', 'like', "%{$search}%"));
            });
        }

        $paginator = $query->paginate((int) $request->query('per_page', 30));

        return response()->json([
            'data' => collect($paginator->items())->map->toApiArray(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'summary' => [
                'pending' => InvoiceRequest::query()->where('status', 'pending')->count(),
                'issued' => InvoiceRequest::query()->where('status', 'issued')->count(),
                'amount' => (float) InvoiceRequest::query()->sum('amount'),
            ],
        ]);
    }

    public function adminUpdate(Request $request, InvoiceRequest $invoice): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'issued', 'rejected'])],
            'invoice_no' => ['nullable', 'string', 'max:80'],
            'remark' => ['nullable', 'string', 'max:255'],
            'title' => ['sometimes', 'required', 'string', 'max:120'],
            'tax_no' => ['nullable', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:120'],
            'type' => ['sometimes', Rule::in(['personal', 'company'])],
        ]);

        if ($data['status'] === 'issued' && trim((string) ($data['invoice_no'] ?? '')) === '') {
            return response()->json(['message' => '开票完成时请填写发票号码'], 422);
        }

        $payload = [
            'status' => $data['status'],
            'invoice_no' => $data['invoice_no'] ?? $invoice->invoice_no,
            'remark' => $data['remark'] ?? $invoice->remark,
            'handled_by' => $request->attributes->get('auth_user')->id,
            'issued_at' => $data['status'] === 'issued' ? now() : null,
        ];

        foreach (['title', 'tax_no', 'email', 'type'] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }

        $invoice->update($payload);

        return response()->json(['data' => $invoice->fresh()->load(['user', 'order'])->toApiArray(), 'message' => '发票状态已更新']);
    }

    public function adminUpload(Request $request, InvoiceRequest $invoice): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
        ]);

        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension() ?: 'pdf');
        $extension = in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true) ? $extension : 'pdf';
        $directory = public_path('invoices');
        File::ensureDirectoryExists($directory);

        $filename = 'invoice-'.$invoice->id.'-'.Str::random(28).'.'.$extension;
        $file->move($directory, $filename);

        if ($invoice->invoice_file && str_starts_with((string) $invoice->invoice_file, 'invoices/')) {
            $old = public_path((string) $invoice->invoice_file);
            if (is_file($old)) {
                @unlink($old);
            }
        }

        $invoice->update([
            'invoice_file' => 'invoices/'.$filename,
            'invoice_file_name' => $file->getClientOriginalName(),
        ]);

        return response()->json([
            'data' => $invoice->fresh()->load(['user', 'order'])->toApiArray(),
            'message' => '电子票据已上传',
        ]);
    }

    public function adminGenerate(InvoiceRequest $invoice, InvoiceReceiptService $receipts): JsonResponse
    {
        if (trim((string) $invoice->invoice_no) === '') {
            return response()->json(['message' => '请先填写并保存发票号码，再生成电子收据'], 422);
        }

        try {
            $invoice = $receipts->generate($invoice);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $invoice->toApiArray(),
            'message' => '电子收据已生成',
        ]);
    }

    private function validatedProfile(Request $request): array
    {
        return $request->validate([
            'type' => ['required', Rule::in(['personal', 'company'])],
            'title' => ['required', 'string', 'max:120'],
            'tax_no' => ['nullable', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:255'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_account' => ['nullable', 'string', 'max:80'],
            'is_default' => ['nullable', 'boolean'],
        ]) + ['is_default' => false];
    }

    private function ensureOwner(Request $request, InvoiceProfile $profile): void
    {
        abort_unless($profile->user_id === $request->attributes->get('auth_user')->id, 403);
    }
}
