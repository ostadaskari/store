<?php

namespace App\Http\Controllers\Front;

use App\Jobs\SendOrderNotificationsJob;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentAttempt;
use App\Models\Shipping;
use App\Models\UserAddress;
use App\Models\Warehouse\Product;
use App\Models\Warehouse\StoreReservation;
use App\Services\CartSnapshot;
use App\Services\BehpardashtOutcome;
use App\Services\StoreReservationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use SoapClient;
use Exception;
use RuntimeException;
use Illuminate\Support\Str;
use Throwable;

class CartController extends Controller
{
    /**
     * Get WSDL URL dynamically from configuration.
     */
    protected function getWsdlUrl(): string
    {
        return config('services.behpardasht.wsdl', 'https://bpm.shaparak.ir/pgwchannel/services/pgw?wsdl');
    }

    /**
     * Get Start Pay URL dynamically from configuration.
     */
    protected function getStartPayUrl(): string
    {
        return config('services.behpardasht.start_pay_url', 'https://bpm.shaparak.ir/pgwchannel/startpay.mellat');
    }

    public function add(Product $product)
    {
        $qty = filter_var(request('qty', 1), FILTER_VALIDATE_INT);
        if ($qty === false || $qty < 1) {
            return request()->ajax()
                ? response()->json(['status' => 'error', 'message' => 'تعداد انتخابی معتبر نیست.'], 422)
                : back()->with('error', 'تعداد انتخابی معتبر نیست.');
        }

        $price = $product->display_price_toman;
        if (empty($price) || $price <= 0) {
            $errorMsg = 'این محصول در حال حاضر قیمت‌گذاری نشده و امکان افزودن آن به سبد خرید وجود ندارد.';
            if (request()->ajax()) {
                return response()->json(['status' => 'error', 'message' => $errorMsg], 422);
            }
            return back()->with('error', $errorMsg);
        }

        if ($qty > $product->store_sellable_qty) {
            $errorMsg = 'تعداد انتخاب شده بیشتر از موجودی قابل فروش است. موجودی فعلی: ' . $product->store_sellable_qty;
            if (request()->ajax()) {
                return response()->json(['status' => 'error', 'message' => $errorMsg], 422);
            }
            return back()->with('error', $errorMsg);
        }

        $existingItem = \Cart::get($product->id);
        if ($existingItem) {
            $totalInCart = $existingItem->quantity + $qty;
            if ($totalInCart > $product->store_sellable_qty) {
                $errorMsg = 'شما قبلاً این محصول را در سبد دارید. مجموعاً نمی‌توانید بیش از ' . $product->store_sellable_qty . ' عدد سفارش دهید.';
                if (request()->ajax()) {
                    return response()->json(['status' => 'error', 'message' => $errorMsg], 422);
                }
                return back()->with('error', $errorMsg);
            }
        }

        \Cart::add([
            'id' => $product->id,
            'name' => $product->part_number,
            'price' => $price,
            'discount_percent' => $product->price->discount_percent ?? 0,
            'quantity' => $qty,
            'attributes' => [
                'slug' => $product->slug,
                'image' => $product->coverImage->url ?? '',
                'original_price' => $product->price->original_price ?? $price,
                'discount_percent' => $product->price->discount_percent ?? 0,
            ],
        ]);

        if (request()->ajax()) {
            return response()->json([
                'status' => 'success',
                'message' => 'محصول با موفقیت به سبد خرید اضافه شد.',
                'count_html' => view('front.layouts._cart_count')->render(),
                'list_html' => view('front.layouts._cart_dropdown')->render(),
            ]);
        }

        return back()->with('success', 'محصول به سبد اضافه شد.');
    }

    public function index()
    {
        $header_title = 'سبد خرید';
        return view('front.cart.index', [
            'cart' => \Cart::getContent(),
            'total' => \Cart::getTotal(),
            'header_title' => $header_title
        ]);
    }

    public function update($id)
    {
        $item = \Cart::get($id);
        if (!$item) return back()->with('error', 'محصول یافت نشد.');

        $newQty = (int)request('qty');
        $product = Product::find($item->id);

        if (!$product || $newQty < 1 || $newQty > $product->store_sellable_qty) {
            return back()->with('error', 'تعداد انتخابی بیش از موجودی قابل فروش است.');
        }

        \Cart::update($id, [
            'quantity' => ['relative' => false, 'value' => $newQty]
        ]);

        return back()->with('success', 'بروزرسانی انجام شد.');
    }

    public function ajaxUpdate($id)
    {
        $item = \Cart::get($id);
        if (!$item) return response()->json(['error' => 'محصول یافت نشد'], 404);

        $newQty = (int)request('qty');
        $product = Product::find($item->id);

        if (!$product || $newQty < 1 || $newQty > $product->store_sellable_qty) {
            return response()->json([
                'error' => 'تعداد انتخاب شده بیشتر از موجودی قابل فروش است. حداکثر: ' . ($product->store_sellable_qty ?? 0)
            ], 422);
        }

        \Cart::update($id, [
            'quantity' => ['relative' => false, 'value' => $newQty]
        ]);

        return response()->json([
            'success'     => true,
            'line_total'  => (\Cart::get($id)->price * \Cart::get($id)->quantity),
            'grand_total' => \Cart::getTotal(),
            'count_html'  => view('front.layouts._cart_count')->render(),
            'list_html'   => view('front.layouts._cart_dropdown')->render(),
        ]);
    }

    public function ajaxRemove($id)
    {
        \Cart::remove($id);

        return response()->json([
            'success'     => true,
            'grand_total' => \Cart::getTotal(),
            'is_empty'    => \Cart::isEmpty(),
            'count_html'  => view('front.layouts._cart_count')->render(),
            'list_html'   => view('front.layouts._cart_dropdown')->render(),
        ]);
    }

    public function remove($id)
    {
        \Cart::remove($id);
        return back()->with('success', 'محصول حذف شد.');
    }

    public function clear()
    {
        return back()->with('error', 'سبد خرید پس از تایید قطعی پرداخت خالی می‌شود.');
    }

    public function checkout()
    {
        $header_title = 'صفحه پرداخت';
        $shippings = Shipping::active()
            ->orderBy('sort_order')
            ->get();

        if (!Auth::check()) {
            return redirect()->route('client.login.mobile.form')->with('error', 'برای ادامه فرآیند خرید، ابتدا وارد حساب کاربری خود شوید.');
        }

        $cartFingerprint = CartSnapshot::contentFingerprint();
        $checkoutKey = session('checkout.idempotency');
        if (!is_array($checkoutKey) || !hash_equals((string) ($checkoutKey['fingerprint'] ?? ''), $cartFingerprint)) {
            $checkoutKey = ['fingerprint' => $cartFingerprint, 'key' => (string) Str::uuid()];
            session(['checkout.idempotency' => $checkoutKey]);
        }
        $checkoutIdempotencyKey = $checkoutKey['key'];
        return view('front.cart.checkout', compact('header_title', 'shippings', 'checkoutIdempotencyKey'));
    }

    protected function generateUniqueOrderNumber(): string
    {
        do {
            $orderNumber = (string) random_int(100000000, 999999999);
        } while (Order::where('order_number', $orderNumber)->exists());

        return $orderNumber;
    }

    public function place_order(Request $request)
    {
        $request->validate([
            'user_address_id' => 'required|integer|exists:user_addresses,id',
            'email'           => 'nullable|email|max:255',
            'shipping_slug'   => 'required|string|exists:shippings,slug',
            'payment_method'  => 'required|string|in:credit,cash',
            'checkout_idempotency_key' => 'required|uuid',
            'company_name'    => 'nullable|string|max:100',
            'note'            => 'nullable|string',
        ]);

        if (\Cart::getContent()->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'سبد خرید شما خالی است.']);
        }

        $address = UserAddress::where('id', $request->user_address_id)
            ->where('user_id', Auth::id())
            ->first();

        if (!$address) {
            return response()->json(['status' => false, 'message' => 'آدرس انتخابی معتبر نیست یا متعلق به شما نمی‌باشد.']);
        }

        $shipping = Shipping::where('slug', $request->shipping_slug)->firstOrFail();

        $cartTotal = \Cart::getTotal();
        $discountAmount = session('cart.discount.amount') ?? 0;
        $shippingAmount = $shipping->price;
        $totalAmount = ($cartTotal + $shippingAmount) - $discountAmount;
        $discountCode = session('cart.discount.code') ?? null;
        $cartSessionFingerprint = CartSnapshot::sessionFingerprint();
        $cartContentFingerprint = CartSnapshot::contentFingerprint();

        $existingByKey = Order::where('checkout_idempotency_key', $request->checkout_idempotency_key)
            ->where('user_id', Auth::id())
            ->first();
        if ($existingByKey) {
            if (!hash_equals((string) $existingByKey->checkout_cart_fingerprint, $cartContentFingerprint)) {
                return response()->json(['status' => false, 'message' => 'سبد خرید پس از شروع این درخواست تغییر کرده است. صفحه تسویه‌حساب را رفرش کنید.'], 409);
            }
            if (in_array(strtolower((string) $existingByKey->status), ['failed', 'cancelled', 'canceled'], true)) {
                session()->forget('checkout.idempotency');
                return response()->json(['status' => false, 'message' => 'پرداخت سفارش قبلی ناموفق بوده است. صفحه را رفرش کنید تا تلاش جدیدی آغاز شود.'], 409);
            }
            try {
                app(StoreReservationService::class)->reserveOrder($existingByKey);
                CartSnapshot::rememberOrderSnapshot((int) $existingByKey->id, $cartSessionFingerprint, $cartContentFingerprint);
            } catch (Throwable $e) {
                Log::error('Retry could not finish warehouse reservation creation.', ['order_id' => $existingByKey->id, 'error' => $e->getMessage()]);
                return response()->json(['status' => false, 'message' => 'ثبت سفارش در حال تکمیل است. چند لحظه بعد دوباره تلاش کنید.'], 503);
            }
            return response()->json([
                'status' => true,
                'message' => 'این درخواست قبلاً ثبت شده است.',
                'redirect' => url('checkout/payment?order_id=' . base64_encode($existingByKey->id)),
            ]);
        }

// 🚀 بررسی حداقل مبلغ سبد خرید (۵۰۰,۰۰۰ تومان)
        $minOrderAmount = 500000;
        if ($totalAmount < $minOrderAmount) {
            return response()->json([
                'status'  => false,
                'message' => 'مبلغ کل سبد خرید باید حداقل ۵۰۰,۰۰۰ تومان باشد. (مبلغ فعلی: ' . number_format($totalAmount) . ' تومان)'
            ]);
        }

        $userEmail = $request->input('email') ?? Auth::user()->email ?? 'no-email@example.com';

        try {
            DB::beginTransaction();

            // بررسی موجودی انبار
            foreach (\Cart::getContent() as $item) {
                $product = Product::find($item->id);

                if (!$product || $item->quantity > $product->store_sellable_qty) {
                    DB::rollBack();
                    return response()->json([
                        'status' => false,
                        'message' => "موجودی محصول به پایان رسیده یا کمتر از مقدار درخواستی شماست. (موجودی فعلی: " . ($product->store_sellable_qty ?? 0) . " عدد)"
                    ]);
                }
            }

            $orderNumber = $this->generateUniqueOrderNumber();
            $order = Order::create([
                'user_id' => Auth::id(),
                'order_number' => $orderNumber,
                'user_address_id' => $address->id,
                'first_name' => $request->first_name ?? Auth::user()->first_name ?? '',
                'last_name' => $request->last_name ?? Auth::user()->last_name ?? '',
                'email' => $userEmail,
                'company_name' => $request->company_name,
                'note' => $request->note,
                'shipping_id' => $shipping->id,
                'discount_code' => $discountCode,
                'discount_amount' => $discountAmount,
                'shipping_amount' => $shippingAmount,
                'total_amount' => $totalAmount,
                'payment_method' => $request->payment_method,
                'status' => 'pending',
                'is_payment' => false,
                'checkout_idempotency_key' => $request->checkout_idempotency_key,
                'checkout_cart_fingerprint' => $cartContentFingerprint,
            ]);

            // ثبت آیتم‌های سفارش
            foreach (\Cart::getContent() as $item) {
                OrderItem::create([
                    'order_id'         => $order->id,
                    'product_id'       => $item->id,
                    'quantity'         => $item->quantity,
                    'original_price'   => $item->attributes->original_price,
                    'discount_percent' => $item->attributes->discount_percent,
                    'price'            => $item->price,
                    'total_price'      => $item->quantity * $item->price,
                ]);
            }

            DB::commit();
            try {
                app(StoreReservationService::class)->reserveOrder($order);
            } catch (Throwable $reservationException) {
                Log::error('Order committed but warehouse reservation creation needs retry.', ['order_id' => $order->id, 'error' => $reservationException->getMessage()]);
                return response()->json(['status' => false, 'message' => 'سفارش ثبت شده و در حال رزرو موجودی است. چند لحظه بعد دوباره تلاش کنید.'], 503);
            }
            CartSnapshot::rememberOrderSnapshot((int) $order->id, $cartSessionFingerprint, $cartContentFingerprint);

            return response()->json([
                'status'   => true,
                'message'  => "سفارش با موفقیت ثبت شد.",
                'redirect' => url('checkout/payment?order_id=' . base64_encode($order->id))
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            $racedOrder = Order::where('checkout_idempotency_key', $request->checkout_idempotency_key)
                ->where('user_id', Auth::id())->first();
            if ($racedOrder && hash_equals((string) $racedOrder->checkout_cart_fingerprint, $cartContentFingerprint)) {
                try {
                    app(StoreReservationService::class)->reserveOrder($racedOrder);
                    CartSnapshot::rememberOrderSnapshot((int) $racedOrder->id, $cartSessionFingerprint, $cartContentFingerprint);
                } catch (Throwable $reservationException) {
                    Log::error('Raced checkout could not finish warehouse reservation creation.', ['order_id' => $racedOrder->id, 'error' => $reservationException->getMessage()]);
                    return response()->json(['status' => false, 'message' => 'ثبت سفارش در حال تکمیل است. چند لحظه بعد دوباره تلاش کنید.'], 503);
                }
                return response()->json(['status' => true, 'message' => 'این درخواست قبلاً ثبت شده است.', 'redirect' => url('checkout/payment?order_id=' . base64_encode($racedOrder->id))]);
            }
            Log::error('Order Placement Failed: ' . $e->getMessage());
            return response()->json([
                'status'  => false,
                'message' => 'خطا در ثبت نهایی سفارش. لطفا مجددا تلاش کنید.',
            ]);
        }
    }

    public function checkout_payment(Request $request)
    {
        if (empty($request->order_id)) {
            return redirect()->route('cart.checkout')->with('error', "پارامتر سفارش نامعتبر است.");
        }

        $order_id = base64_decode($request->order_id, true);
        if (!$order_id || !ctype_digit($order_id)) {
            return redirect()->route('cart.checkout')->with('error', 'شناسه سفارش نامعتبر است.');
        }
        $order = Order::find($order_id);

        if (!$order) {
            return redirect()->route('cart.checkout')->with('error', "سفارش مورد نظر یافت نشد.");
        }

        if ($order->user_id !== Auth::id()) {
            return redirect()->route('cart.checkout')->with('error', "خطای امنیتی: سفارش برای کاربر فعلی نیست.");
        }

        if ($order->is_payment) {
            CartSnapshot::clearIfUnchanged((int) $order->id);
            return redirect('cart')->with('success', 'پرداخت این سفارش قبلاً تایید شده است.');
        }

        try {
            $reservation = app(StoreReservationService::class)->reserveOrder($order);
        } catch (Exception $e) {
            Log::error('Warehouse reservation failed before Mellat redirect.', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            return redirect()->route('cart.checkout')->with('error', 'رزرو موجودی سفارش انجام نشد؛ پرداخت آغاز نشد.');
        }
        if ($reservation->state === 'released') {
            return redirect()->route('cart.checkout')->with('error', 'رزرو این سفارش آزاد شده است؛ لطفاً سفارش جدید ثبت کنید.');
        }

        // COD is unpaid and uses a non-expiring inventory hold.
        if ($order->payment_method === 'cash') {
            if ($reservation->state === 'cod_held' && $order->status === 'processing') {
                return redirect('cart')->with('success', 'سفارش پرداخت در محل شما در حال پردازش است.');
            }
            $order->status = 'processing';
            $order->is_payment = false;
            $order->save();
            try {
                app(StoreReservationService::class)->reserveOrder($order);
            } catch (Throwable $syncException) {
                Log::warning('COD order status could not be synchronized to MegaBag yet.', ['order_id' => $order->id, 'error' => $syncException->getMessage()]);
            }

            // 🚀 دیسپچ کردن جاب نوتیفیکیشن برای پرداخت در محل
            SendOrderNotificationsJob::dispatch($order);

            return redirect('cart')->with('success', "سفارش شما با موفقیت ثبت شد و به صورت پرداخت در محل است.");
        }

        // 2. پرداخت آنلاین به پرداخت ملت (Credit)
        if ($order->payment_method === 'credit') {
            try {
                $terminalId   = config('services.behpardasht.terminal_id');
                $userName     = config('services.behpardasht.username');
                $userPassword = config('services.behpardasht.password');
                [$attempt, $attemptCreated] = DB::transaction(function () use ($order, $reservation) {
                    Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                    $existingAttempt = PaymentAttempt::where('order_id', $order->id)
                        ->whereIn('request_state', ['initiating', 'redirected', 'uncertain'])
                        ->latest('id')->lockForUpdate()->first();
                    if ($existingAttempt) return [$existingAttempt, false];

                    do {
                        $gatewayOrderId = (string) random_int(100000000, 999999999);
                    } while (PaymentAttempt::where('gateway_order_id', $gatewayOrderId)->exists());
                    $snapshot = CartSnapshot::orderSnapshot((int) $order->id) ?? [];
                    $newAttempt = PaymentAttempt::create([
                        'order_id' => $order->id,
                        'idempotency_key' => 'order:' . $order->id . ':attempt:' . (string) Str::uuid(),
                        'gateway_order_id' => $gatewayOrderId,
                        'sale_order_id' => $gatewayOrderId,
                        'reservation_id' => (string) $reservation->id,
                        'request_state' => 'initiating',
                        'verification_state' => 'pending',
                        'reservation_sync_state' => 'pending',
                        'cart_session_fingerprint' => $snapshot['session'] ?? CartSnapshot::sessionFingerprint(),
                        'cart_snapshot_fingerprint' => $snapshot['content'] ?? CartSnapshot::contentFingerprint(),
                        'requested_at' => now(),
                    ]);
                    return [$newAttempt, true];
                }, 3);

                if ($attempt && $attempt->request_state === 'redirected' && $attempt->ref_id) {
                    return view('front.cart.behpardasht_redirect', ['startPayUrl' => $this->getStartPayUrl(), 'refId' => $attempt->ref_id]);
                }
                if ($attempt && $attempt->request_state === 'uncertain') {
                    return view('front.cart.payment_result', ['status' => 'pending', 'message' => 'وضعیت درخواست پرداخت مشخص نیست؛ موجودی برای بررسی حفظ شده است.', 'order' => $order]);
                }
                if ($attempt && $attempt->request_state === 'initiating' && !$attemptCreated) {
                    return view('front.cart.payment_result', ['status' => 'pending', 'message' => 'درخواست پرداخت در حال بررسی است؛ از ارسال مجدد خودداری کنید.', 'order' => $order]);
                }
                $orderId      = (int) $attempt->gateway_order_id;
                $amountRial   = (int) ($order->total_amount * 10); // تومان به ریال
                $localDate    = date('Ymd');
                $localTime    = date('His');
                $additionalData = '';
                $callBackUrl  = route('payment.behpardasht.callback');
                $payerId      = 0;

                $client = new SoapClient($this->getWsdlUrl(), [
                    'encoding' => 'UTF-8',
                    'trace'    => 1,
                    'exceptions' => true,
                    'connection_timeout' => 15
                ]);

                $parameters = [
                    'terminalId'     => $terminalId,
                    'userName'       => $userName,
                    'userPassword'   => $userPassword,
                    'orderId'        => $orderId,
                    'amount'         => $amountRial,
                    'localDate'      => $localDate,
                    'localTime'      => $localTime,
                    'additionalData' => $additionalData,
                    'callBackUrl'    => $callBackUrl,
                    'payerId'        => $payerId,
                ];

                $result = $client->bpPayRequest($parameters);
                $resData = explode(',', $result->return);

                $resCode = $resData[0];

                if ($resCode == '0') {
                    $refId = $resData[1] ?? null;
                    if (!$refId) throw new RuntimeException('Mellat response omitted RefId.');
                    $attempt->ref_id = (string) $refId;
                    $attempt->request_state = 'redirected';
                    $attempt->redirected_at = now();
                    $attempt->safe_response_details = ['pay_request_code' => (string) $resCode];
                    $attempt->save();

                    return view('front.cart.behpardasht_redirect', [
                        'startPayUrl' => $this->getStartPayUrl(),
                        'refId'       => $refId
                    ]);
                } else {
                    $errorMessage = $this->getBehpardashtErrorMessage($resCode);
                    Log::error("Behpardasht PayRequest Error Code {$resCode}: {$errorMessage}");

                    $definitive = BehpardashtOutcome::isDefinitivePayRequestFailure((string) $resCode);
                    $attempt->request_state = $definitive ? 'failed' : 'uncertain';
                    $attempt->verification_state = $definitive ? 'failed' : 'uncertain';
                    $attempt->gateway_response_code = (string) $resCode;
                    $attempt->safe_response_details = ['pay_request_code' => (string) $resCode];
                    $attempt->save();
                    if ($definitive) {
                        $order->status = 'failed';
                        $order->save();
                        session()->forget('checkout.idempotency');
                        try {
                            $released = app(StoreReservationService::class)->releaseDefinitivelyFailed(
                                (int) $reservation->id,
                                'Definitive Mellat pay request failure code ' . $resCode,
                                'reservation-release:pay-request:' . $attempt->id
                            );
                            $attempt->reservation_sync_state = $released ? 'released' : 'retry';
                            $attempt->save();
                        } catch (Throwable $releaseException) {
                            $attempt->reservation_sync_state = 'retry';
                            $attempt->last_reconciled_at = now();
                            $attempt->save();
                            Log::warning('Definitive PayRequest failure release will retry.', ['payment_attempt_id' => $attempt->id, 'error' => $releaseException->getMessage()]);
                        }
                    }

                    // بازگشت به صفحه تسویه‌حساب (checkout)
                    return redirect()->route('cart.checkout')->with('error', 'خطا در اتصال به درگاه به پرداخت: ' . $errorMessage);
                }

            } catch (Exception $e) {
                if (isset($attempt)) {
                    $attempt->request_state = 'uncertain';
                    $attempt->verification_state = 'uncertain';
                    $attempt->safe_response_details = ['request_error' => 'Gateway request outcome unknown'];
                    $attempt->save();
                }
                Log::warning('Behpardasht request outcome uncertain.', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                return view('front.cart.payment_result', ['status' => 'pending', 'message' => 'وضعیت درخواست پرداخت مشخص نیست؛ موجودی تا بررسی وضعیت درگاه رزرو باقی می‌ماند.', 'order' => $order]);
            }
        }

        return redirect()->route('cart.checkout')->with('error', "خطا در فرآیند پرداخت. لطفا دوباره تلاش کنید.");
    }

    public function behpardashtCallback(Request $request)
    {
        $refId           = $request->input('RefId');
        $resCode         = $request->input('ResCode');
        $saleOrderId     = $request->input('SaleOrderId');
        $saleReferenceId = $request->input('SaleReferenceId');

        $attempt = PaymentAttempt::where('gateway_order_id', (string) $saleOrderId)
            ->orWhere('sale_order_id', (string) $saleOrderId)
            ->first();
        $order = $attempt ? $attempt->order : null;

        if (!$order) {
            return view('front.cart.payment_result', [
                'status'  => 'error',
                'message' => 'سفارش متناظر یافت نشد.',
                'order'   => null
            ]);
        }

        if ($resCode != '0') {
            $errorMessage = $this->getBehpardashtErrorMessage($resCode);
            $definitive = BehpardashtOutcome::isDefinitiveCallbackFailure((string) $resCode);
            $mayRelease = false;
            DB::transaction(function () use ($attempt, $order, $resCode, $refId, $definitive, &$mayRelease) {
                $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $lockedAttempt = PaymentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                if ($lockedAttempt->verification_state === 'succeeded' || $lockedOrder->is_payment) return;
                $lockedAttempt->callback_received_at = now();
                $lockedAttempt->gateway_response_code = (string) $resCode;
                $lockedAttempt->request_state = $definitive ? 'failed' : 'uncertain';
                $lockedAttempt->verification_state = $definitive ? 'failed' : 'uncertain';
                $lockedAttempt->safe_response_details = ['callback_code' => (string) $resCode, 'ref_id' => $refId];
                $lockedAttempt->save();
                if ($definitive) {
                    $lockedOrder->status = 'canceled';
                    $lockedOrder->is_payment = false;
                    $lockedOrder->save();
                    $mayRelease = true;
                }
            });
            $attempt->refresh();
            if ($mayRelease && $attempt->reservation_id) {
                $released = app(StoreReservationService::class)->releaseDefinitivelyFailed(
                    (int) $attempt->reservation_id,
                    'Mellat callback definitively failed/canceled with code ' . $resCode,
                    'reservation-release:callback:' . $attempt->id
                );
                $attempt->reservation_sync_state = $released ? 'released' : 'retry';
                $attempt->save();
                if ($released) session()->forget('checkout.idempotency');
            }

            return view('front.cart.payment_result', [
                'status'          => 'error',
                'message'         => $errorMessage,
                'order'           => $order,
                'saleReferenceId' => $saleReferenceId
            ]);
        }

        try {
            $terminalId   = config('services.behpardasht.terminal_id');
            $userName     = config('services.behpardasht.username');
            $userPassword = config('services.behpardasht.password');

            $client = new SoapClient($this->getWsdlUrl(), [
                'encoding' => 'UTF-8',
                'trace'    => 1,
                'exceptions' => true,
            ]);

            $parameters = [
                'terminalId'      => $terminalId,
                'userName'        => $userName,
                'userPassword'    => $userPassword,
                'orderId'         => (int) $attempt->gateway_order_id,
                'saleOrderId'     => (int) $saleOrderId,
                'saleReferenceId' => (int) $saleReferenceId
            ];

            $verifySettleResult = $client->bpVerifySettleRequest($parameters);
            $verifyResCode = $verifySettleResult->return;

            if ($verifyResCode == '0' || $verifyResCode == '43' || $verifyResCode == '45') {

                $notify = false;
                DB::transaction(function () use ($attempt, $order, $saleReferenceId, $verifyResCode, &$notify) {
                    $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                    $lockedAttempt = PaymentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                    $notify = $lockedAttempt->verification_state !== 'succeeded';
                    $lockedAttempt->callback_received_at = $lockedAttempt->callback_received_at ?: now();
                    $lockedAttempt->verification_state = 'succeeded';
                    $lockedAttempt->settlement_state = (string) $verifyResCode === '45' ? 'settled' : 'verified';
                    $lockedAttempt->gateway_response_code = (string) $verifyResCode;
                    $lockedAttempt->sale_reference_id = (string) $saleReferenceId;
                    $lockedAttempt->verified_at = $lockedAttempt->verified_at ?: now();
                    $lockedAttempt->safe_response_details = ['verify_settle_code' => (string) $verifyResCode, 'ref_id' => $lockedAttempt->ref_id];
                    $lockedAttempt->reservation_sync_state = 'pending';
                    $lockedAttempt->save();
                    $lockedOrder->is_payment = true;
                    $lockedOrder->status = 'processing';
                    $lockedOrder->transaction_id = (string) $saleReferenceId;
                    $lockedOrder->payment_data = ['gateway' => 'behpardasht', 'attempt_id' => $lockedAttempt->id, 'verify_settle_code' => (string) $verifyResCode, 'sale_reference_id' => (string) $saleReferenceId];
                    $lockedOrder->save();
                    if ($notify && !$lockedAttempt->notification_dispatched_at) {
                        $lockedAttempt->notification_dispatched_at = now();
                        $lockedAttempt->save();
                    } else {
                        $notify = false;
                    }
                });

                try {
                    if (!$attempt->reservation_id) throw new RuntimeException('Verified payment has no synchronized warehouse reservation reference.');
                    app(StoreReservationService::class)->confirmPaid((int) $attempt->reservation_id, 'reservation-paid:payment-attempt:' . $attempt->id);
                    $attempt->reservation_sync_state = 'confirmed';
                    $attempt->save();
                } catch (Exception $syncException) {
                    $attempt->reservation_sync_state = 'retry';
                    $attempt->last_reconciled_at = now();
                    $attempt->reconciliation_retry_count++;
                    $attempt->save();
                    Log::error('Verified payment could not be synchronized to MegaBag; retry retained.', ['payment_attempt_id' => $attempt->id, 'error' => $syncException->getMessage()]);
                }

                CartSnapshot::clearIfUnchanged((int) $order->id);
                if ($notify) SendOrderNotificationsJob::dispatch($order);


                return view('front.cart.payment_result', [
                    'status'          => 'success',
                    'message'         => 'پرداخت با موفقیت انجام شد و سفارش شما به جریان افتاد.',
                    'order'           => $order,
                    'saleReferenceId' => $saleReferenceId
                ]);

            } else {
                $errorMessage = $this->getBehpardashtErrorMessage($verifyResCode);
                $definitive = BehpardashtOutcome::isDefinitiveVerificationFailure((string) $verifyResCode);
                $mayRelease = false;
                DB::transaction(function () use ($attempt, $order, $verifyResCode, $definitive, &$mayRelease) {
                    $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                    $lockedAttempt = PaymentAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                    if ($lockedAttempt->verification_state === 'succeeded' || $lockedOrder->is_payment) return;
                    $lockedAttempt->callback_received_at = now();
                    $lockedAttempt->gateway_response_code = (string) $verifyResCode;
                    $lockedAttempt->request_state = $definitive ? 'failed' : 'uncertain';
                    $lockedAttempt->verification_state = $definitive ? 'failed' : 'uncertain';
                    $lockedAttempt->safe_response_details = ['verify_settle_code' => (string) $verifyResCode];
                    $lockedAttempt->save();
                    if ($definitive) {
                        $lockedOrder->status = 'failed';
                        $lockedOrder->is_payment = false;
                        $lockedOrder->save();
                        $mayRelease = true;
                    }
                });
                $attempt->refresh();
                if ($mayRelease && $attempt->reservation_id) {
                    $released = app(StoreReservationService::class)->releaseDefinitivelyFailed(
                        (int) $attempt->reservation_id,
                        'Mellat verify-settle definitive failure code ' . $verifyResCode,
                        'reservation-release:verify:' . $attempt->id
                    );
                    $attempt->reservation_sync_state = $released ? 'released' : 'retry';
                    $attempt->save();
                    if ($released) session()->forget('checkout.idempotency');
                }

                return view('front.cart.payment_result', [
                    'status'          => 'error',
                    'message'         => 'خطا در تایید نهایی تراکنش: ' . $errorMessage,
                    'order'           => $order,
                    'saleReferenceId' => $saleReferenceId
                ]);
            }

        } catch (Exception $e) {
            $attempt->request_state = 'uncertain';
            $attempt->verification_state = 'uncertain';
            $attempt->safe_response_details = ['verify_error' => 'Gateway verification outcome unknown'];
            $attempt->callback_received_at = $attempt->callback_received_at ?: now();
            $attempt->save();
            Log::error('Behpardasht VerifySettle Exception: ' . $e->getMessage());
            return view('front.cart.payment_result', [
                'status'  => 'error',
                'message' => 'خطای غیرمنتظره در تایید تراکنش بانکی. در صورت کسر وجه ظرف ۷۲ ساعت به حساب شما بازخواهد گشت.',
                'order'   => $order
            ]);
        }
    }

    private function getBehpardashtErrorMessage($code)
    {
        $errors = [
            '0'   => 'تراکنش با موفقیت انجام شد.',
            '11'  => 'شماره کارت نامعتبر است.',
            '12'  => 'موجودی کافی نیست.',
            '13'  => 'رمز کارت نادرست است.',
            '14'  => 'تعداد دفعات وارد کردن رمز بیش از حد مجاز است.',
            '15'  => 'کارت نامعتبر است.',
            '16'  => 'دفعات برداشت وجه بیش از حد مجاز است.',
            '17'  => 'کاربر از انجام تراکنش منصرف شده است.',
            '18'  => 'تاریخ انقضای کارت گذشته است.',
            '19'  => 'مبلغ برداشت وجه بیش از حد مجاز است.',
            '21'  => 'پذیرنده نامعتبر است.',
            '23'  => 'خطای امنیتی رخ داده است.',
            '24'  => 'اطلاعات کاربری پذیرنده نامعتبر است.',
            '25'  => 'مبلغ نامعتبر است.',
            '31'  => 'پاسخ نامعتبر است.',
            '32'  => 'فرمت اطلاعات وارد شده صحیح نمی‌باشد.',
            '33'  => 'حساب نامعتبر است.',
            '34'  => 'خطای سیستمی درگاه بانک.',
            '35'  => 'تاریخ نامعتبر است.',
            '41'  => 'شماره درخواست تکراری است.',
            '42'  => 'تراکنش خرید یافت نشد.',
            '43'  => 'قبلا درخواست Verify داده شده است.',
            '44'  => 'درخواست Verify یافت نشد.',
            '45'  => 'تراکنش Settle شده است.',
            '46'  => 'تراکنش Settle نشده است.',
            '47'  => 'تراکنش Settle یافت نشد.',
            '48'  => 'تراکنش Reverse (برگشت داده) شده است.',
            '51'  => 'تراکنش تکراری است.',
            '54'  => 'تراکنش مرجع موجود نیست.',
            '55'  => 'تراکنش نامعتبر است.',
            '56'  => 'خطا در تاییدیه مالک کارت (مانا).',
            '57'  => 'خطا در استعلام هویت دارنده کارت (احراز هویت قوی).',
            '61'  => 'خطا در واریز وجه.',
            '62'  => 'مسیر بازگشت به سایت در دامنه ثبت شده برای پذیرنده قرار ندارد.',
            '98'  => 'سقف استفاده از رمز ایستا به پایان رسیده است.',
            '111' => 'صادر کننده کارت نامعتبر است.',
            '112' => 'خطای سوییچ صادر کننده کارت.',
            '113' => 'پاسخی از سامانه مقصد دریافت نشد.',
            '114' => 'دارنده کارت مجاز به انجام این تراکنش نیست.',
            '115' => 'شما امکان انجام این تراکنش را ندارید.',
            '116' => 'صادر کننده کارت قادر به پاسخگویی نیست.',
            '117' => 'صادر کننده کارت در حال حاضر قادر به پاسخگویی نیست.',
            '412' => 'شناسه قبض نادرست است.',
            '413' => 'شناسه پرداخت نادرست است.',
            '415' => 'زمان جلسه کاری به پایان رسیده است.',
            '417' => 'شناسه پرداخت کننده نامعتبر است.',
        ];

        return $errors[$code] ?? "خطای ناشناخته بانکی (کد خطا: {$code})";
    }
}
