<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\EmployeeActivityLogger;
use App\Services\SalesOrderFulfillmentService;
use App\Services\SalesOrderPartialService;
use App\Services\SalesOrderPurgeService;
use App\Services\SalesOrderService;
use App\Services\SalesOrderStatementService;
use App\Support\OnlineStore\OnlineStoreValues;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SalesOrdersController extends Controller
{
    public function __construct(
        protected SalesOrderService $service,
        protected SalesOrderFulfillmentService $fulfillmentService,
        protected SalesOrderPartialService $partialService,
        protected SalesOrderStatementService $statementService,
        protected SalesOrderPurgeService $purgeService,
    ) {}

    public function index(Request $request)
    {
        try {
            $filters = $request->validate([
                'status' => 'nullable|string|max:40',
                'search' => 'nullable|string|max:255',
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date',
                'include_hidden' => 'nullable|boolean',
                'has_stock_shortage' => 'nullable|boolean',
                'has_customer_debt' => 'nullable|boolean',
                'has_carrier_receivable' => 'nullable|boolean',
                'stuck_assigned_to' => 'nullable|integer|exists:users,id',
                'origin' => ['nullable', OnlineStoreValues::originRule()],
            ]);

            return response()->json([
                'status' => 'success',
                'sales_orders' => $this->service->list($filters),
                'status_counts' => $this->service->statusCounts($filters),
                'financial_summary' => $this->service->financialSummary($filters),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function show(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
            ]);

            $order = $this->service->show((int) $data['sales_order_id']);

            return response()->json([
                'status' => 'success',
                'sales_order' => $this->service->formatDetail($order),
            ], 200);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function store(Request $request)
    {
        try {
            $order = $this->saveWithNoteImages($request, fn () => $this->service->store($request->user(), $request));
            $this->logSalesOrderActivity($request, $order, 'created_sales_order', 'إنشاء طلبية مبيعات');

            return response()->json([
                'status' => 'success',
                'message' => __('messages.sales_order_created'),
                'sales_order' => $this->service->formatDetail($order),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function checkStock(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'nullable|integer|exists:sales_orders,id',
                'items' => 'required|array|min:1',
                'items.*.product_id' => 'required|integer|exists:products,id',
                'items.*.size_color_id' => 'nullable|integer',
                'items.*.quantity' => 'required|integer|min:1',
                'items.*.is_hidden' => 'nullable|boolean',
            ]);

            $result = $this->service->checkStockImpact($data);

            return response()->json([
                'status' => 'success',
                'has_conflicts' => $result['has_conflicts'],
                'conflicts' => $result['conflicts'],
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function stockAvailability(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'nullable|integer|exists:sales_orders,id',
                'product_ids' => 'required|array|min:1|max:500',
                'product_ids.*' => 'integer|exists:products,id',
            ]);

            $availability = $this->service->productStockAvailability($data);

            return response()->json([
                'status' => 'success',
                'availability' => $availability,
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function update(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
            ]);

            $order = $this->saveWithNoteImages($request, fn () => $this->service->update(
                $request->user(),
                (int) $data['sales_order_id'],
                $request
            ));
            $this->logSalesOrderActivity($request, $order, 'updated_sales_order', 'تعديل طلبية مبيعات');

            return response()->json([
                'status' => 'success',
                'message' => __('messages.sales_order_updated'),
                'sales_order' => $this->service->formatDetail($order),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function confirm(Request $request)
    {
        return $this->transition($request, 'confirm', __('messages.sales_order_confirmed'));
    }

    public function destroy(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
                'force' => 'sometimes|boolean',
                'reason' => 'required_if:force,1,true|nullable|string|max:1000',
                'password' => 'required_if:force,1,true|nullable|string',
            ]);
            $force = $request->boolean('force');
            if ($force && ($request->user()->type !== 'admin' || ! Hash::check((string) ($data['password'] ?? ''), $request->user()->password))) {
                throw ValidationException::withMessages(['password' => ['الحذف الإجباري للأدمن فقط، ويتطلب كلمة مرور صحيحة.']]);
            }
            $order = $this->service->deleteUnconfirmed(
                $request->user(),
                (int) $data['sales_order_id'],
                $force,
                $data['reason'] ?? null,
            );
            $this->logSalesOrderActivity(
                $request,
                $order,
                $force ? 'force_deleted_unconfirmed_sales_order' : 'deleted_unconfirmed_sales_order',
                $force ? 'حذف إجباري لطلبية مبيعات غير مؤكدة' : 'حذف طلبية مبيعات غير مؤكدة'
            );

            return response()->json([
                'status' => 'success',
                'message' => __('messages.sales_order_deleted'),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => collect($e->errors())->flatten()->first() ?? __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('sales_orders.delete_failed', ['order_id' => $request->input('sales_order_id'), 'message' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => 'تعذر حذف الطلبية. تم تسجيل سبب الخطأ للمراجعة؛ لم تكتمل عملية الحذف.',
            ], 200);
        }
    }

    public function deletionPreview(Request $request)
    {
        $data = $request->validate(['sales_order_id' => 'required|integer|exists:sales_orders,id']);

        return response()->json(['status' => 'success', 'data' => $this->purgeService->deletionPreview((int) $data['sales_order_id'])]);
    }

    public function addNote(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
                'scope' => 'required|in:internal,external',
                'note' => 'nullable|string|max:2000',
                'images' => 'nullable|array|max:5',
                'images.*' => ['required', 'file', new \App\Rules\SalesOrderNoteAttachment],
            ]);
            $images = $request->file('images', []);
            if (trim((string) ($data['note'] ?? '')) === '' && $images === []) {
                throw ValidationException::withMessages(['note' => ['أضف نص الملاحظة أو مرفقًا واحدًا على الأقل.']]);
            }
            app(\App\Services\SalesOrderNotesService::class)->add(
                $request->user(), (int) $data['sales_order_id'], $data['scope'], $data['note'] ?? null, $images,
            );
            $order = $this->service->show((int) $data['sales_order_id']);
            $this->logSalesOrderActivity($request, $order, 'added_sales_order_note', 'إضافة ملاحظة على طلبية مبيعات');

            return response()->json(['status' => 'success', 'sales_order' => $this->service->formatDetail($order)]);
        } catch (ValidationException $e) {
            return response()->json(['status' => 'error', 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['status' => 'error', 'message' => 'تعذر حفظ الملاحظة ومرفقاتها. أعد المحاولة.']);
        }
    }

    public function markReady(Request $request)
    {
        return $this->transition($request, 'ready', __('messages.sales_order_ready'));
    }

    public function handover(Request $request)
    {
        return $this->fulfillmentAction($request, 'handover', __('messages.sales_order_handover'));
    }

    public function deliver(Request $request)
    {
        return $this->fulfillmentAction($request, 'deliver', __('messages.sales_order_delivered'));
    }

    public function settle(Request $request)
    {
        return $this->fulfillmentAction($request, 'settle', __('messages.sales_order_settled'));
    }

    public function archive(Request $request)
    {
        return $this->fulfillmentAction($request, 'archive', __('messages.sales_order_archived'));
    }

    public function uploadMedia(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
                'media' => 'required|array',
                'media.*' => 'file|max:51200|mimes:jpg,jpeg,png,webp,gif,heic,mp4,mov,avi,mkv,webm',
                'category' => 'nullable|string|in:general,items_group,packaged,testing,document',
            ]);

            $files = $request->file('media', []);
            if (! is_array($files)) {
                $files = $files ? [$files] : [];
            }
            $files = array_values(array_filter($files));
            if ($files === []) {
                $collected = [];
                foreach ($request->allFiles() as $key => $file) {
                    if (! str_starts_with((string) $key, 'media')) {
                        continue;
                    }
                    if (is_array($file)) {
                        foreach ($file as $f) {
                            if ($f) {
                                $collected[] = $f;
                            }
                        }
                    } elseif ($file) {
                        $collected[] = $file;
                    }
                }
                $files = $collected;
            }

            $order = $this->fulfillmentService->uploadMedia(
                $request->user(),
                (int) $data['sales_order_id'],
                $files,
                $data['category'] ?? null
            );

            return response()->json([
                'status' => 'success',
                'message' => __('messages.sales_order_media_uploaded'),
                'sales_order' => $this->service->formatDetail($this->service->show($order->id)),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            \Log::error('sales_order.media_upload_failed', [
                'order_id' => $request->input('sales_order_id'),
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => config('app.debug')
                    ? $e->getMessage()
                    : __('messages.something_wrong'),
            ], 200);
        }
    }

    public function cancel(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
                'note' => 'nullable|string|max:500',
            ]);

            $order = $this->service->cancel(
                $request->user(),
                (int) $data['sales_order_id'],
                $data['note'] ?? null
            );
            $this->logSalesOrderActivity($request, $order, 'canceled_sales_order', 'إلغاء طلبية مبيعات');

            $message = $order->status === 'returned'
                ? __('messages.sales_order_returned')
                : __('messages.sales_order_canceled');

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'sales_order' => $this->service->formatDetail($this->service->show($order->id)),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function revertStatus(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
                'note' => 'nullable|string|max:500',
            ]);

            $order = $this->service->revertStatus(
                $request->user(),
                (int) $data['sales_order_id'],
                $data['note'] ?? null
            );
            $this->logSalesOrderActivity($request, $order, 'reverted_sales_order', 'إرجاع حالة طلبية');

            return response()->json([
                'status' => 'success',
                'message' => __('messages.sales_order_reverted'),
                'sales_order' => $this->service->formatDetail($order),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function postpone(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
                'postponed_until' => 'required|date|after:now',
                'reason' => 'nullable|string|max:500',
                'stuck_type' => 'nullable|string|in:customer,address,phone,delivery,collection,stock,other',
                'stuck_assigned_to' => 'nullable|integer|exists:users,id',
                'stuck_follow_up_at' => 'nullable|date|after:now',
            ]);

            $order = $this->service->postpone(
                $request->user(),
                (int) $data['sales_order_id'],
                $data['postponed_until'],
                $data['reason'] ?? null,
                $data
            );
            $this->logSalesOrderActivity($request, $order, 'postponed_sales_order', 'تأجيل طلبية مبيعات');

            return response()->json([
                'status' => 'success',
                'message' => __('messages.sales_order_postponed'),
                'sales_order' => $this->service->formatDetail($order),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function resolveStuck(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
                'target_status' => 'required|string|in:ready,with_delivery,review,partial_delivered,partial_return,returned,canceled',
                'note' => 'required|string|max:2000',
            ]);
            $order = $this->service->resolveStuck(
                $request->user(), (int) $data['sales_order_id'],
                $data['target_status'] ?? null, $data['note'] ?? null
            );
            $this->logSalesOrderActivity($request, $order, 'resolved_sales_order_stuck', 'معالجة طلبية عالقة');

            return response()->json([
                'status' => 'success',
                'message' => 'تمت معالجة الطلبية العالقة بنجاح.',
                'sales_order' => $this->service->formatDetail($order),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json(['status' => 'error', 'message' => __('messages.validation_failed'), 'errors' => $e->errors()], 200);
        }
    }

    public function partialDeliver(Request $request)
    {
        return $this->partialAction($request, 'partial_deliver', __('messages.sales_order_partial_delivered'));
    }

    public function followUp(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
            ]);

            $child = $this->partialService->createFollowUpOrder(
                $request->user(),
                (int) $data['sales_order_id']
            );

            return response()->json([
                'status' => 'success',
                'message' => __('messages.sales_order_follow_up_created'),
                'sales_order' => $this->service->formatDetail($this->service->show((int) $data['sales_order_id'])),
                'follow_up_order' => [
                    'id' => $child->id,
                    'serial_number' => $child->serial_number,
                    'status' => $child->status,
                    'total' => (float) $child->total,
                ],
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function partialReturn(Request $request)
    {
        return $this->partialAction($request, 'partial_return', __('messages.sales_order_partial_returned'));
    }

    public function alternativeReturn(Request $request)
    {
        return $this->partialAction($request, 'alternative_return', __('messages.sales_order_alternative_returned'));
    }

    public function statement(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
            ]);

            $order = $this->service->show((int) $data['sales_order_id']);
            $report = $this->statementService->generatePdfUrl($order);

            return response()->json([
                'status' => 'success',
                'report' => $report,
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.sales_order_statement_failed'),
            ], 200);
        }
    }

    private function partialAction(Request $request, string $action, string $message)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
                'items' => 'nullable|array',
                'items.*.item_id' => 'required_with:items|integer',
                'items.*.quantity' => 'required_with:items|integer|min:1',
                'replacement_items' => 'nullable|array',
                'replacement_items.*.product_id' => 'required_with:replacement_items|integer|exists:products,id',
                'replacement_items.*.quantity' => 'required_with:replacement_items|integer|min:1',
                'replacement_items.*.unit_price' => 'required_with:replacement_items|numeric|min:0',
                'replacement_items.*.size_id' => 'nullable|integer',
                'replacement_items.*.size_color_id' => 'nullable|integer',
                'note' => 'nullable|string|max:500',
                'payment_amount' => 'nullable|numeric|min:0',
                'payment_box_id' => 'nullable|integer|exists:boxes,id',
            ]);

            $orderId = (int) $data['sales_order_id'];
            $user = $request->user();

            $order = match ($action) {
                'partial_deliver' => $this->partialService->partialDeliver(
                    $user,
                    $orderId,
                    $data['items'] ?? [],
                    $data
                ),
                'partial_return' => $this->partialService->partialReturn(
                    $user,
                    $orderId,
                    $data['items'] ?? [],
                    $data['note'] ?? null
                ),
                'alternative_return' => $this->partialService->alternativeReturn(
                    $user,
                    $orderId,
                    $data['items'] ?? [],
                    $data['replacement_items'] ?? [],
                    $data['note'] ?? null
                ),
                default => throw new \InvalidArgumentException('Unknown action'),
            };

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'sales_order' => $this->service->formatDetail($this->service->show($order->id)),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function markStuck(Request $request)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
                'reason' => 'required|string|max:500',
                'stuck_type' => 'required|string|in:customer,address,phone,delivery,collection,stock,other',
                'stuck_assigned_to' => 'nullable|integer|exists:users,id',
                'stuck_follow_up_at' => 'nullable|date|after:now',
            ]);

            $order = $this->service->markStuck(
                $request->user(),
                (int) $data['sales_order_id'],
                $data['reason'],
                $data
            );
            $this->logSalesOrderActivity($request, $order, 'marked_sales_order_stuck', 'تعليم طلبية عالقة');

            return response()->json([
                'status' => 'success',
                'message' => __('messages.sales_order_marked_stuck'),
                'sales_order' => $this->service->formatDetail($order),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function bulkStatus(Request $request)
    {
        try {
            $data = $request->validate([
                'order_ids' => 'required|array|min:1|max:50',
                'order_ids.*' => 'integer|exists:sales_orders,id',
                'action' => 'required|string|in:confirm,mark_ready,cancel',
            ]);

            $result = $this->service->bulkStatusAction(
                $request->user(),
                array_map('intval', $data['order_ids']),
                (string) $data['action']
            );

            return response()->json([
                'status' => 'success',
                'message' => __('messages.sales_order_bulk_done', ['count' => $result['updated']]),
                'updated' => $result['updated'],
                'failed' => $result['failed'],
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function purgePreview(Request $request)
    {
        try {
            $data = $request->validate([
                'before' => 'required|date_format:Y-m-d',
                'max_order_id' => 'nullable|integer|min:1',
                'mode' => 'nullable|string|in:with_effects,orders_only_reset',
            ]);
            $cutoff = Carbon::createFromFormat('Y-m-d', $data['before'])
                ->endOfDay();

            return response()->json([
                'status' => 'success',
                'data' => $this->purgeService->preview(
                    $cutoff,
                    isset($data['max_order_id']) ? (int) $data['max_order_id'] : null,
                    $data['mode'] ?? SalesOrderPurgeService::MODE_WITH_EFFECTS,
                ),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('sales_orders.purge_preview_failed', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => config('app.debug') ? $e->getMessage() : __('messages.something_wrong'),
            ], 200);
        }
    }

    public function purge(Request $request)
    {
        try {
            $data = $request->validate([
                'before' => 'required|date_format:Y-m-d',
                'max_order_id' => 'required|integer|min:1',
                'password' => 'required|string',
                'confirmation' => 'required|string|in:DELETE',
                'mode' => 'required|string|in:with_effects,orders_only_reset',
            ]);
            $user = $request->user();
            if (! $user || $user->type !== 'admin') {
                return response()->json([
                    'status' => 'error',
                    'message' => __('messages.unauthorized'),
                ], 200);
            }
            if (! Hash::check($data['password'], $user->password)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'كلمة مرور الأدمن غير صحيحة',
                ], 200);
            }

            $cutoff = Carbon::createFromFormat('Y-m-d', $data['before'])
                ->endOfDay();
            $result = $this->purgeService->purge(
                $user,
                $cutoff,
                (int) $data['max_order_id'],
                $data['mode'],
            );

            try {
                Logs::createLog(
                    'تنظيف الطلبيات التجريبية',
                    'قام الأدمن '.$user->name.' بحذف '.((int) $result['orders_count']).' طلبية حتى '.$data['before'],
                    'sales'
                );
            } catch (\Throwable $logException) {
                \Log::warning('sales_orders.purge_audit_log_failed', [
                    'admin_id' => $user->id,
                    'orders_count' => (int) $result['orders_count'],
                    'message' => $logException->getMessage(),
                ]);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'تم تنظيف '.((int) $result['orders_count']).' طلبية تجريبية بنجاح',
                'data' => $result,
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => collect($e->errors())->flatten()->first() ?? __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('sales_orders.purge_failed', [
                'message' => $e->getMessage(),
                'before' => $request->input('before'),
                'max_order_id' => $request->input('max_order_id'),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => config('app.debug') ? $e->getMessage() : __('messages.something_wrong'),
            ], 200);
        }
    }

    public function purgeBackups()
    {
        try {
            return response()->json([
                'status' => 'success',
                'data' => $this->purgeService->backups(),
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('sales_orders.purge_backups_failed', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => config('app.debug') ? $e->getMessage() : __('messages.something_wrong'),
            ], 200);
        }
    }

    public function restorePurgeBackup(Request $request, int $backupId)
    {
        try {
            $data = $request->validate([
                'password' => 'required|string',
                'confirmation' => 'required|string|in:RESTORE',
            ]);
            $user = $request->user();
            if (! $user || $user->type !== 'admin') {
                return response()->json([
                    'status' => 'error',
                    'message' => __('messages.unauthorized'),
                ], 200);
            }
            if (! Hash::check($data['password'], $user->password)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'كلمة مرور الأدمن غير صحيحة',
                ], 200);
            }

            $backup = $this->purgeService->restoreBackup($user, $backupId);
            try {
                Logs::createLog(
                    'استرجاع نسخة طلبيات محذوفة',
                    'قام الأدمن '.$user->name.' باسترجاع '.((int) $backup['orders_count']).' طلبية من النسخة '.$backup['reference'],
                    'sales'
                );
            } catch (\Throwable $logException) {
                \Log::warning('sales_orders.purge_restore_audit_log_failed', [
                    'admin_id' => $user->id,
                    'backup_id' => $backupId,
                    'message' => $logException->getMessage(),
                ]);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'تم استرجاع '.((int) $backup['orders_count']).' طلبية بنجاح',
                'data' => $backup,
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => collect($e->errors())->flatten()->first() ?? __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('sales_orders.purge_restore_failed', [
                'message' => $e->getMessage(),
                'backup_id' => $backupId,
            ]);

            return response()->json([
                'status' => 'error',
                'message' => config('app.debug') ? $e->getMessage() : __('messages.something_wrong'),
            ], 200);
        }
    }

    private function transition(Request $request, string $action, string $message)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
            ]);

            $order = match ($action) {
                'confirm' => $this->service->confirm($request->user(), (int) $data['sales_order_id']),
                'ready' => $this->service->markReady($request->user(), (int) $data['sales_order_id']),
                default => throw new \InvalidArgumentException('Unknown action'),
            };
            $this->logSalesOrderActivity($request, $order, $action.'_sales_order', $message);

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'sales_order' => $this->service->formatDetail($order),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            \Log::error('sales_order.transition_failed', [
                'action' => $action,
                'order_id' => $request->input('sales_order_id'),
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => config('app.debug')
                    ? $e->getMessage()
                    : __('messages.something_wrong'),
            ], 200);
        }
    }

    private function fulfillmentAction(Request $request, string $action, string $message)
    {
        try {
            $data = $request->validate([
                'sales_order_id' => 'required|integer|exists:sales_orders,id',
                'delivery_company_id' => 'nullable|integer|exists:delivery_companies,id',
                'delivery_company_name' => 'nullable|string|max:255',
                'tracking_number' => 'nullable|string|max:100',
                'carrier_contact_name' => 'nullable|string|max:255',
                'carrier_contact_phone' => 'nullable|string|max:50',
                'carrier_office_name' => 'nullable|string|max:255',
                'carrier_vehicle_number' => 'nullable|string|max:50',
                'carrier_delivery_cost' => 'nullable|numeric|min:0',
                'payment_amount' => 'nullable|numeric|min:0',
                'payment_box_id' => 'nullable|integer|exists:boxes,id',
                'delivery_settled_amount' => 'nullable|numeric|min:0',
                'archive_after_settlement' => 'nullable|boolean',
                'carrier_fee' => 'nullable|numeric|min:0',
                'source' => 'nullable|string|in:carrier,customer_debt',
                'idempotency_key' => 'nullable|string|max:100',
                'notes' => 'nullable|string|max:2000',
            ]);

            $orderId = (int) $data['sales_order_id'];
            $user = $request->user();

            $order = match ($action) {
                'handover' => $this->fulfillmentService->handoverToDelivery($user, $orderId, $data),
                'deliver' => $this->fulfillmentService->markDelivered($user, $orderId, $data),
                'settle' => $this->fulfillmentService->settleDelivery($user, $orderId, $data),
                'archive' => $this->fulfillmentService->archive($user, $orderId),
                default => throw new \InvalidArgumentException('Unknown action'),
            };
            $this->logSalesOrderActivity($request, $order, $action.'_sales_order', $message);

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'sales_order' => $this->service->formatDetail($this->service->show($order->id)),
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Exception $e) {
            \Log::error('sales_order.fulfillment_failed', [
                'action' => $action,
                'order_id' => $request->input('sales_order_id'),
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => config('app.debug')
                    ? $e->getMessage()
                    : __('messages.something_wrong'),
            ], 200);
        }
    }

    private function saveWithNoteImages(Request $request, callable $save): \App\Models\SalesOrder
    {
        if ($request->has('order_data')) {
            $request->validate(['order_data' => 'required|json']);
            $payload = json_decode($request->input('order_data'), true);
            if (! is_array($payload) || array_is_list($payload)) {
                throw ValidationException::withMessages(['order_data' => ['بيانات الطلبية غير صالحة.']]);
            }
            unset($payload['sales_order_id'], $payload['note_images']);
            $request->merge($payload);
        }
        $request->validate([
            'note_images' => 'nullable|array|max:5',
            'note_images.*' => ['required', 'file', new \App\Rules\SalesOrderNoteAttachment],
        ]);
        $paths = [];
        try {
            return DB::transaction(function () use ($request, $save, &$paths) {
                $order = $save();
                $images = $request->file('note_images', []);
                if ($images !== []) {
                    $note = app(\App\Services\SalesOrderNotesService::class)->add(
                        $request->user(), (int) $order->id, 'internal', null, $images,
                    );
                    $paths = $note->media->pluck('path')->all();
                    $order->unsetRelation('noteLog');
                }

                return $order;
            });
        } catch (\Throwable $e) {
            if (config('platform.mode') !== 'platform') {
                Storage::disk('public')->delete($paths);
            }
            throw $e;
        }
    }

    private function logSalesOrderActivity(Request $request, $order, string $action, string $title): void
    {
        app(EmployeeActivityLogger::class)->log(
            null,
            $request->user(),
            'sales',
            $action,
            $title,
            $title.' رقم '.($order->serial_number ?? $order->id).' بقيمة '.number_format((float) ($order->total ?? 0), 2, '.', ''),
            $order,
            (float) ($order->total ?? 0),
            [
                'order_number' => $order->serial_number ?? null,
                'status' => $order->status ?? null,
                'customer_name' => $order->customer_name ?? null,
            ],
            'sales_order',
            (int) $order->id
        );
    }
}
