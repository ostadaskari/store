<?php

use App\Services\CaptchaService;
use Illuminate\Http\Request;

use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\DiscountController;
use App\Http\Controllers\Admin\InformationController;
use App\Http\Controllers\Admin\MessageController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\ProductSEOController;
use App\Http\Controllers\Admin\CategorySEOController;
use App\Http\Controllers\Admin\ShippingController;

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordController;

use App\Http\Controllers\Auth\RegisterController;

use App\Http\Controllers\Front\CaptchaController;
use App\Http\Controllers\Front\CartController;
use App\Http\Controllers\Front\CartCouponController;
use App\Http\Controllers\Front\HomeController;
use App\Http\Controllers\Front\CategoryController as FrontCategoryController;
use App\Http\Controllers\Front\CategoryDirectoryController;
use App\Http\Controllers\Front\LocationController;
use App\Http\Controllers\Front\ProductController as FrontProductController;
use App\Http\Controllers\Front\UserAddressController;
use App\Http\Controllers\User\ProfileController;
use App\Http\Controllers\User\ReviewController;
use App\Http\Controllers\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\User\UserDashboardController;
use App\Http\Controllers\User\UserInvoiceController;
use App\Http\Controllers\User\UserOrderController;
use App\Http\Controllers\User\WishlistController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\PriceController;

use App\Http\Controllers\Front\SearchController;
use App\Http\Controllers\Front\FilterSearchController;

Route::prefix('filter-search')->group(function () {
    Route::get('/', [FilterSearchController::class, 'index'])->name('filter.search.index');
    Route::get('/features/{category_id?}', [FilterSearchController::class, 'getFeatures'])->name('filter.search.features');
    Route::get('/results', [FilterSearchController::class, 'getResults'])->name('filter.search.results');
});

Route::middleware('user')->group(callback: function(){
    Route::get('/user/dashboard', [UserDashboardController::class, 'dashboard'])->name('user.dashboard');
    Route::get('/user/orders', [UserOrderController::class, 'orders'])->name('user.orders');
    // Main invoices page (user.invoices)
    Route::get('/user/invoices', [UserInvoiceController::class, 'index'])->name('user.invoices');
    // AJAX endpoint for fetching/searching/paginating invoices
    Route::get('/user/invoices/fetch', [UserInvoiceController::class, 'fetchInvoices'])->name('user.invoices.fetch');

    Route::get('/user/profile', [ProfileController::class, 'index'])->name('user.profile');
    // Route for updating personal info (Form 1)
    Route::post('/user/profile/update-info', [ProfileController::class, 'updateProfile'])
        ->name('user.profile.updateProfile');

    // Route for updating bank info (Form 2)
    Route::post('/user/profile/update-bank', [ProfileController::class, 'updateBankInfo'])
        ->name('user.profile.updateBankInfo');

    // Route for changing password (Form 3)
    Route::post('/user/profile/update-password', [ProfileController::class, 'updatePassword'])
        ->name('user.profile.updatePassword');

    // add to wishlist
    Route::post('/add_to_wishlist', [WishlistController::class, 'toggle'])->name('wishlist.toggle');


    Route::get('/wishlist', [WishlistController::class, 'index'])->name('wishlist.index');

    // Review
    Route::post('/reviews', [ReviewController::class, 'storeOrUpdate'])->name('user.reviews.store');
    Route::delete('/reviews/{id}', [ReviewController::class, 'destroy'])->name('user.reviews.destroy');



});

Route::middleware('admin')->group(callback: function(){

    Route::get('/admin/dashboard',[DashboardController::class,'dashboard']);
    Route::get('/admin/dashboard/chart-data', [DashboardController::class, 'chartData'])
        ->name('admin.dashboard.chart');


    Route::get('/admin/admin/list',[AdminController::class,'list']);
    Route::get('/admin/admin/add',[AdminController::class,'add']);
    Route::post('/admin/admin/add',[AdminController::class,'insert']);

    Route::get('/admin/admin/edit/{id}',[AdminController::class,'edit']);
    Route::post('/admin/admin/edit/{id}',[AdminController::class,'update']);
    Route::get('/admin/admin/delete/{id}',[AdminController::class,'delete']);

    Route::get('/admin/category/list',[CategoryController::class,'index']);
    Route::get('/admin/category/flat', [CategoryController::class, 'indexFlat']);

    Route::get('/admin/product/list',[ProductController::class,'index']);

    Route::get('/admin/banners', [BannerController::class, 'index'])->name('banners.index');
    Route::post('/admin/banners', [BannerController::class, 'store'])->name('banners.store');
    Route::delete('/admin/banners/{id}', [BannerController::class, 'destroy'])->name('banners.destroy');
    Route::post('/admin/banners/order', [BannerController::class, 'updateOrder'])->name('banners.updateOrder');

    Route::get('/admin/product-seo', [ProductSEOController::class,'index'])->name('product_seo.index');
    Route::post('/admin/product-seo/save', [ProductSEOController::class, 'storeOrUpdate'])->name('product_seo.save');
    Route::get('/admin/category-seo', [CategorySEOController::class, 'index'])->name('category_seo.index');
    Route::post('/admin/category-seo/save', [CategorySEOController::class, 'save'])->name('category_seo.save');

    Route::get('/admin/information', [InformationController::class,'index'])->name('information.index');
    Route::post('/admin/information/save', [InformationController::class, 'storeOrUpdate'])->name('information.save');

    Route::get('/admin/prices', [PriceController::class, 'index'])->name('admin.prices.index');
    Route::post('/admin/prices/settings', [PriceController::class, 'saveSettings'])->name('admin.prices.saveSettings');
    Route::post('/admin/prices/save', [PriceController::class, 'saveProductPrice'])->name('admin.prices.saveProduct');

    Route::get('/admin/prices/export', [PriceController::class, 'exportExcel'])->name('admin.prices.export');
    Route::post('/admin/prices/import-preview', [PriceController::class, 'importPreview'])->name('admin.prices.import.preview');
    Route::post('/admin/prices/import-confirm', [PriceController::class, 'importConfirm'])->name('admin.prices.import.confirm');

    Route::get('/admin/discounts/search', [DiscountController::class, 'ajaxSearch'])->name('admin.discounts.ajaxSearch');
    Route::resource('/admin/discounts', DiscountController::class)->names('admin.discounts');

    Route::get('/admin/shippings', [ShippingController::class, 'index'])->name('admin.shippings.index');
    Route::post('/admin/shippings', [ShippingController::class, 'store'])->name('admin.shippings.store'); // create
    Route::put('/admin/shippings/{shipping}', [ShippingController::class, 'update'])->name('admin.shippings.update'); // update
    Route::delete('/admin/shippings/{shipping}', [ShippingController::class, 'destroy'])->name('admin.shippings.destroy'); // soft delete
    Route::post('/admin/shippings/{shipping}/toggle-status', [ShippingController::class, 'toggleStatus'])->name('admin.shippings.toggleStatus');

    Route::get('/admin/orders', [OrderController::class, 'list'])->name('admin.orders.list');
    Route::get('/admin/orders/{order}', [OrderController::class, 'show'])->name('admin.orders.show');
    // New route for AJAX status update
    Route::post('admin/orders/update-status', [OrderController::class, 'updateStatus'])->name('admin.orders.update.status');

    Route::get('admin/customers',[CustomerController::class,'list'])->name('admin.customers.list');
    Route::get('admin/customers/{userId}/addresses', [CustomerController::class, 'showAddresses'])->name('admin.customers.addresses');
    Route::get('/admin/customers/delete/{id}',[CustomerController::class,'delete'])->name('admin.customers.delete');


    Route::get('/admin/reviews', [AdminReviewController::class, 'index'])->name('admin.reviews.index');
    Route::post('/admin/reviews/update-status', [AdminReviewController::class, 'updateStatus'])->name('admin.reviews.updateStatus');
    Route::delete('/admin/reviews/{id}', [AdminReviewController::class, 'destroy'])->name('admin.user.reviews.destroy');
    Route::post('/admin/reviews/reply', [AdminReviewController::class, 'reply'])->name('admin.reviews.reply');
    Route::delete('/admin/reviews/{id}/reply', [AdminReviewController::class, 'deleteReply'])->name('admin.reviews.reply.delete');

    //messages
    Route::get('/admin/messages', [MessageController::class, 'index'])->name('admin.messages.index');
    Route::get('/admin/messages/{id}', [MessageController::class, 'show'])->name('admin.messages.show');
    Route::delete('/admin/messages/{id}', [MessageController::class, 'destroy'])->name('admin.messages.destroy');

});

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/about', [HomeController::class, 'about'])->name('about');

// Display CONTACT page
Route::get('/contact', [HomeController::class, 'contact'])->name('contact');
Route::get('/categories', [CategoryDirectoryController::class, 'index'])->name('categories.index');
// Generate Captcha Image
Route::get('/captcha/image', [CaptchaController::class, 'generate'])->name('captcha.image');
// Handle Form Submission
Route::post('/contact/send', [HomeController::class, 'sendContact'])->name('contact.send');

Route::get('/category/{slug}',[FrontCategoryController::class,'show'])->name('category.show');

// AJAX update route (must be OUTSIDE prefix!)
Route::post('/cart/ajax/update/{id}', [CartController::class, 'ajaxUpdate'])
    ->name('cart.ajax.update');
Route::post('/cart/ajax/remove/{id}', [CartController::class, 'ajaxRemove'])
    ->name('cart.ajax.remove');

// Normal cart routes
Route::prefix('cart')->group(function () {

    Route::post('/add/{product}', [CartController::class, 'add'])->name('cart.add');
    Route::get('/', [CartController::class, 'index'])->name('cart.index');
    Route::post('/update/{id}', [CartController::class, 'update'])->name('cart.update');
    Route::get('/remove/{id}', [CartController::class, 'remove'])->name('cart.remove');
    Route::get('/clear', [CartController::class, 'clear'])->name('cart.clear');


    // apply discount on Cart
    Route::post('/coupon/apply', [CartCouponController::class, 'apply'])->name('cart.coupon.apply');
    Route::post('/coupon/remove', [CartCouponController::class, 'remove'])->name('cart.coupon.remove');

});

// روت‌های خرید و پرداخت (نیازمند لاگین)
Route::middleware('user')->group(function () {
    Route::get('/checkout', [CartController::class, 'checkout'])->name('cart.checkout');
    Route::post('/checkout/place_order', [CartController::class, 'place_order'])->name('checkout.place_order');
    Route::get('/checkout/payment', [CartController::class, 'checkout_payment'])->name('checkout.payment');
});

// روت بازگشت از درگاه بانک ملت (عمومی و بدون CSRF)
Route::post('/payment/behpardasht/callback', [CartController::class, 'behpardashtCallback'])->name('payment.behpardasht.callback');

// GET request to fetch all saved addresses (Used by loadUserAddresses in JS)
Route::get('/user/addresses', [UserAddressController::class, 'index'])
    ->name('user.addresses.index');

// POST request to save a new address (Used by saveAddressBtn in JS)
Route::post('/user/addresses', [UserAddressController::class, 'store'])
    ->name('user.address.store');
Route::put('/user/addresses/{address}', [UserAddressController::class, 'update'])
    ->name('user.address.update');
Route::delete('/user/addresses/{address}', [UserAddressController::class, 'destroy'])
    ->name('user.address.destroy');
// --- API Route for Iran Locations ---
// این مسیر توسط جاوا اسکریپت در صفحه تسویه حساب برای پر کردن دراپ‌داون استان/شهر استفاده می‌شود.
Route::get('/api/iran/locations', [LocationController::class, 'getIranLocations'])->name('api.iran.locations');

// Admin authentication
Route::get('/admin', [AuthController::class, 'login_admin'])->name('admin.login');
Route::post('/admin/login', [AuthController::class, 'auth_login_admin'])->name('admin.auth');
Route::get('/admin/logout', [AuthController::class, 'logout_admin'])->name('admin.logout');


// Front Authentication Routes (Only accessible when NOT logged in)
Route::middleware('guest')->group(function () {

    // front authentication (Registration Flow)
    // 1. Initial Mobile Input & Sending OTP
    Route::get('/register', [RegisterController::class, 'showMobileForm'])->name('client.register.mobile.form');
    Route::post('/register/send-code', [RegisterController::class, 'sendVerificationCode'])->name('client.register.send.code');
    Route::get('/register/reset', [RegisterController::class, 'resetMobile'])->name('client.register.reset.mobile');

    // 2. Verify OTP Code
    Route::post('/register/verify-code', [RegisterController::class, 'verifyCode'])->name('client.register.verify.code');

    // 3. Final Registration Form (after successful verification)
    Route::get('/register/complete', [RegisterController::class, 'showRegistrationForm'])->name('client.register.final.form');
    Route::post('/register/complete', [RegisterController::class, 'finalRegister'])->name('client.register');


    // front authentication (Login Flow - Mobile OTP)
    Route::get('/login', [LoginController::class, 'showMobileForm'])->name('client.login.mobile.form');
    Route::post('/login/send-code', [LoginController::class, 'sendVerificationCode'])->name('client.login.send.code');
    Route::post('/login/verify-code', [LoginController::class, 'verifyCode'])->name('client.login.verify.code');

    // NEW: Standard Email/Password/Username Login
    Route::post('/login/authenticate', [LoginController::class, 'authenticate'])->name('client.login.authenticate');
    Route::get('/login/mobile/reset', [LoginController::class, 'resetMobileLogin'])->name('client.login.mobile.reset');

    // for OAth with Google
    Route::get('auth/google', [SocialAuthController::class, 'redirectToGoogle'])->name('google.login');
    Route::get('auth/google/callback', [SocialAuthController::class, 'handleGoogleCallback']);
});


Route::get('/search', [SearchController::class, 'index'])->name('search');

Route::get('/search/suggestions', [SearchController::class, 'suggestions'])->name('search.suggestions');

// Route definitions needed for the new flow
Route::get('/social-complete-mobile', [LoginController::class, 'showMobileRegistrationForSocial'])->name('client.social.complete.mobile');
Route::post('/social-send-code', [LoginController::class, 'sendSocialMobileCode'])->name('client.social.send.code');
Route::post('/social-verify-code', [LoginController::class, 'completeSocialRegistration'])->name('client.social.verify.code');

// Logout Route (Only accessible when logged in)
Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth')->name('client.logout');


Route::get('product/{category:slug}/{product:slug}', [FrontProductController::class, 'show'])->name('front.product.show');
Route::post('product/{product}/review', [FrontProductController::class, 'storeReview'])
    ->name('product.review.store');



Route::get('/captcha/refresh', function (Request $request) {
    $key = $request->query('key', 'default');
    return response()->json([
        'svg' => CaptchaService::generate($key)
    ]);
})->name('captcha.refresh');
