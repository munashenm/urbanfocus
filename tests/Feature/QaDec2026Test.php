<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Quotation;
use App\Models\Setting;
use App\Models\User;
use App\Services\CategoryMapperService;
use App\Services\FeedService;
use App\Services\InvoiceService;
use App\Services\QuotationService;
use App\Support\CategoryTree;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class QaDec2026Test extends TestCase
{
    use RefreshDatabase;

    public function test_configured_testimonials_render_and_placeholders_stay_hidden(): void
    {
        config([
            'trust.testimonials' => [[
                'name' => 'Amina R.',
                'company' => 'Buyer, Pretoria',
                'quote' => 'A verified quote from a real customer.',
                'rating' => 5,
            ]],
        ]);

        $html = $this->get(route('home'))->assertOk()->getContent();

        $this->assertStringContainsString('A verified quote from a real customer.', $html);
        $this->assertStringContainsString('Amina R.', $html);
        $this->assertStringNotContainsString('Thabo M.', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringNotContainsString('fonts.googleapis.com', $html);
        $this->assertStringNotContainsString('cdn.jsdelivr.net', $html);
        $this->assertStringContainsString('inter-latin.woff2', $html);
        $this->assertStringContainsString('bootstrap.min.css', $html);
    }

    public function test_registration_numbers_follow_config_and_admin_settings(): void
    {
        config([
            'business.vat_number' => '',
            'business.company_reg' => '',
        ]);

        $hidden = $this->get(route('contact'))->assertOk()->getContent();
        $this->assertStringNotContainsString('VAT No:', $hidden);
        $this->assertStringNotContainsString('Reg No:', $hidden);

        config([
            'business.vat_number' => '4123456789',
            'business.company_reg' => '2020/123456/07',
        ]);

        $shown = $this->get(route('contact'))->assertOk()->getContent();
        $this->assertStringContainsString('VAT No: 4123456789', $shown);
        $this->assertStringContainsString('Reg No: 2020/123456/07', $shown);

        Setting::set('business_vat_number', '4999888777');
        Setting::set('business_company_reg', '');
        config([
            'business.vat_number' => '4123456789',
            'business.company_reg' => '2020/123456/07',
        ]);

        $overridden = $this->get(route('contact'))->assertOk()->getContent();
        $this->assertStringContainsString('VAT No: 4999888777', $overridden);
        $this->assertStringNotContainsString('Reg No:', $overridden);
        $this->assertStringNotContainsString('2020/123456/07', $overridden);

        $product = Product::factory()->create(['stock_quantity' => 3, 'manage_stock' => true, 'in_stock' => true]);
        $checkout = $this->withSession(['cart' => [$product->id => 1]])->get(route('checkout.index'));
        $checkout->assertOk();
        $checkout->assertSee('VAT No: 4999888777', false);
        $checkout->assertDontSee('Reg No:', false);

        $order = Order::create([
            'order_number' => 'UF-1001',
            'payment_status' => 'pending',
            'subtotal' => 100,
            'total' => 100,
            'customer_email' => 'buyer@example.com',
            'billing_first_name' => 'Amina',
            'billing_last_name' => 'Radebe',
            'billing_address_line_1' => '1 Main Road',
            'billing_city' => 'Pretoria',
            'billing_province' => 'Gauteng',
            'billing_postal_code' => '0002',
        ]);
        $invoice = view('invoices.show', app(InvoiceService::class)->data($order))->render();
        $this->assertStringContainsString('VAT No: 4999888777', $invoice);
        $this->assertStringNotContainsString('Reg No:', $invoice);

        $quotation = Quotation::create([
            'quotation_number' => 'Q-1001',
            'customer_name' => 'Amina Radebe',
        ]);
        $quote = view('quotations.document', app(QuotationService::class)->documentData($quotation))->render();
        $this->assertStringContainsString('VAT No: 4999888777', $quote);
    }

    public function test_stock_tones_are_distinct_and_out_of_stock_sorts_last(): void
    {
        app(CategoryMapperService::class)->ensureCanonicalTree();
        CategoryTree::forget();

        $laptops = Category::query()->where('slug', 'laptops')->firstOrFail();

        $inStock = Product::factory()->create([
            'name' => 'In Stock Laptop Alpha',
            'category_id' => $laptops->id,
            'stock_quantity' => 4,
            'manage_stock' => true,
            'in_stock' => true,
            'views' => 1,
        ]);
        $onOrder = Product::factory()->create([
            'name' => 'On Order Laptop Bravo',
            'category_id' => $laptops->id,
            'stock_quantity' => 2,
            'manage_stock' => true,
            'in_stock' => true,
            'views' => 50,
            'specifications' => ['Availability key' => 'available_on_order'],
        ]);
        $out = Product::factory()->create([
            'name' => 'Out Of Stock Laptop Zulu',
            'category_id' => $laptops->id,
            'stock_quantity' => 0,
            'manage_stock' => true,
            'in_stock' => false,
            'views' => 999,
        ]);
        Product::withoutEvents(fn () => $out->forceFill(['is_oos_listable' => true])->save());

        $html = $this->get($laptops->url())->assertOk()->getContent();

        $this->assertStringContainsString('product-stock in-stock', $html);
        $this->assertStringContainsString('product-stock on-order', $html);
        $this->assertStringContainsString('product-stock out-stock', $html);
        $this->assertStringContainsString('AVAILABLE ON ORDER', $html);
        $this->assertLessThan(strpos($html, $out->name), strpos($html, $inStock->name));
        $this->assertLessThan(strpos($html, $out->name), strpos($html, $onOrder->name));
        $this->assertStringContainsString('fetchpriority="high"', $html);
        $this->assertStringContainsString('loading="eager"', $html);
    }

    public function test_laptop_spec_filters_use_stored_attributes(): void
    {
        app(CategoryMapperService::class)->ensureCanonicalTree();
        CategoryTree::forget();

        $laptops = Category::query()->where('slug', 'laptops')->firstOrFail();
        $monitors = Category::query()->where('slug', 'monitors')->firstOrFail();

        Product::factory()->create([
            'name' => 'Core i5 Laptop',
            'category_id' => $laptops->id,
            'specifications' => [
                'Processor' => 'Intel Core i5',
                'Memory' => '16GB',
                'Storage' => '512GB SSD',
                'Display' => '15.6 inch',
            ],
        ]);
        Product::factory()->create([
            'name' => 'Ryzen Laptop',
            'category_id' => $laptops->id,
            'specifications' => [
                'Processor' => 'AMD Ryzen 7',
                'Memory' => '8GB',
                'Storage' => '256GB SSD',
                'Display' => '14 inch',
            ],
        ]);

        $page = $this->get($laptops->url())->assertOk();
        $page->assertSee('Intel Core i5', false);
        $page->assertSee('name="cpu"', false);
        $page->assertSee('name="ram"', false);
        $page->assertSee('name="storage"', false);
        $page->assertSee('name="screen"', false);

        $filtered = $this->get($laptops->url().'?cpu='.urlencode('Intel Core i5'))->assertOk();
        $filtered->assertSee('Core i5 Laptop', false);
        $filtered->assertDontSee('Ryzen Laptop', false);

        $this->get($monitors->url())->assertOk()->assertDontSee('name="cpu"', false);
    }

    public function test_search_ranks_the_product_type_ahead_of_accessories_and_offers_suggestions(): void
    {
        app(CategoryMapperService::class)->ensureCanonicalTree();
        CategoryTree::forget();

        $laptops = Category::query()->where('slug', 'laptops')->firstOrFail();
        $monitors = Category::query()->where('slug', 'monitors')->firstOrFail();
        $cameras = Category::query()->where('slug', 'cctv-cameras')->firstOrFail();
        $accessories = Category::query()->where('slug', 'computer-accessories')->firstOrFail();

        Product::factory()->create([
            'name' => 'HP ProBook 450',
            'brand' => 'HP',
            'category_id' => $laptops->id,
            'views' => 1,
        ]);
        Product::factory()->create([
            'name' => 'HP 65W Laptop Charger',
            'brand' => 'HP',
            'category_id' => $accessories->id,
            'views' => 5000,
        ]);
        Product::factory()->create([
            'name' => 'Dell 27 Monitor',
            'brand' => 'Dell',
            'category_id' => $monitors->id,
            'views' => 1,
        ]);
        Product::factory()->create([
            'name' => 'Dash Cam with Monitor',
            'brand' => '70mai',
            'category_id' => $cameras->id,
            'views' => 8000,
        ]);
        Product::factory()->create([
            'name' => 'Odyssey G5',
            'brand' => 'Samsung',
            'category_id' => $monitors->id,
            'views' => 2,
        ]);

        $laptopsPage = $this->get('/shop?q=hp+laptop')->assertOk()->getContent();
        $this->assertLessThan(strpos($laptopsPage, 'HP 65W Laptop Charger'), strpos($laptopsPage, 'HP ProBook 450'));

        $monitorsPage = $this->get('/shop?q=monitor')->assertOk()->getContent();
        $this->assertLessThan(strpos($monitorsPage, 'Dash Cam with Monitor'), strpos($monitorsPage, 'Dell 27 Monitor'));

        $this->get('/shop?q=samsung+monitor')->assertOk()->assertSee('Odyssey G5', false);

        $empty = $this->get('/shop?q=zzzznotaproduct')->assertOk();
        $empty->assertSee('No products matched', false);
        $empty->assertSee('Browse instead', false);

        $this->get('/search?q=monitor')->assertRedirect('/shop?q=monitor');
    }

    public function test_password_reset_flow_uses_the_mail_notification(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'buyer@example.com',
            'password' => Hash::make('OldPassword1'),
        ]);

        $this->get(route('login'))->assertOk()->assertSee(route('password.request'), false);
        $this->get('/password/reset')->assertOk()->assertSee('Reset your password', false);

        $this->post(route('password.email'), ['email' => 'missing@example.com'])
            ->assertSessionHas('status');

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertSessionHas('status');

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
            $token = $notification->token;

            return true;
        });

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertOk()
            ->assertSee('Choose a new password', false);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'NewPassword1',
            'password_confirmation' => 'NewPassword1',
        ])->assertRedirect(route('login'));

        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'NewPassword1',
        ])->assertRedirect(route('account.dashboard'));
    }

    public function test_product_schema_includes_identifiers_shipping_and_returns_from_config(): void
    {
        config([
            'business.phone_tel' => '0875501813',
            'business.address.postal_code' => '',
            'google-merchant.return_days' => 14,
            'shipping.default_delivery_days' => 3,
        ]);

        $product = Product::factory()->create([
            'name' => 'Schema Laptop',
            'slug' => 'schema-laptop',
            'brand' => 'HP',
            'sku' => 'SCH-1',
            'model_number' => 'HP-250R',
            'barcode' => '6001234567896',
            'price' => 8000,
        ]);

        $html = $this->get(route('products.show', $product))->assertOk()->getContent();
        $this->assertStringContainsString('+27875501813', $html);
        $this->assertStringNotContainsString('+0875501813', $html);
        $this->assertStringContainsString('gtin13', $html);
        $this->assertStringContainsString('6001234567896', $html);
        $this->assertStringContainsString('HP-250R', $html);
        $this->assertStringContainsString('OfferShippingDetails', $html);
        $this->assertStringContainsString('MerchantReturnPolicy', $html);
        $this->assertStringContainsString('merchantReturnDays', $html);
        $this->assertStringContainsString('has-mobile-buy-bar', $html);
        $this->assertStringContainsString('class="mobile-buy-form"', $html);
        $this->assertStringContainsString('name="quantity" value="1"', $html);

        $this->post(route('cart.add', $product))->assertRedirect(route('cart.index'));
        $this->get(route('cart.index'))->assertOk()->assertSee('Schema Laptop', false);

        config(['google-merchant.return_days' => '']);
        $product->refresh();
        $withoutPolicy = $product->toSchemaArray();
        $this->assertArrayNotHasKey('hasMerchantReturnPolicy', $withoutPolicy['offers']);
        $this->assertArrayHasKey('shippingDetails', $withoutPolicy['offers']);
    }

    public function test_google_feed_is_cached_to_a_file_and_includes_identifiers(): void
    {
        $product = Product::factory()->create([
            'name' => 'Feed Monitor',
            'sku' => 'FEED-MON-1',
            'brand' => 'Samsung',
            'model_number' => 'S27R',
            'barcode' => '8806095123456',
            'price' => 3999,
            'short_description' => 'A 27 inch monitor with a normal catalogue description.',
        ]);
        ProductImage::query()->create([
            'product_id' => $product->id,
            'path' => 'products/feed-mon.jpg',
            'is_primary' => true,
            'alt_text' => $product->name,
        ]);

        $path = app(FeedService::class)->googleMerchantFeedPath();
        $this->assertFileExists($path);

        $xml = app(FeedService::class)->googleMerchantXml();
        $this->assertStringContainsString('FEED-MON-1', $xml);
        $this->assertStringContainsString('>Samsung</g:brand>', $xml);
        $this->assertStringContainsString('>8806095123456</g:gtin>', $xml);
        $this->assertStringContainsString('>S27R</g:mpn>', $xml);

        $response = $this->get(route('feeds.google'));
        $response->assertOk();
        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cache);
        $this->assertStringContainsString('max-age=3600', $cache);
        $this->assertStringContainsString('FEED-MON-1', $response->streamedContent());
    }
}
