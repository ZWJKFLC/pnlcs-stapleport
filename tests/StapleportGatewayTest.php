<?php

use App\Events\InvoicePaid;
use App\Models\GatewaySettings;
use App\Models\Invoice;
use App\Models\ModuleCredential;
use App\Models\Transaction;
use App\Services\Module\ModuleRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Modules\Gateways\Stapleport\StapleportModule;

function stapleportConfigure(array $settings): void
{
    foreach ($settings as $name => $value) {
        GatewaySettings::updateOrCreate(['gateway' => 'stapleport', 'setting' => $name], ['value' => $value]);
    }
}

function stapleportSign(array $fields, string $key): array
{
    ksort($fields);

    return $fields + ['sign' => md5(urldecode(http_build_query($fields, '', '&')).$key), 'sign_type' => 'MD5'];
}

function stapleportFields(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML($html);
    $fields = [];
    foreach ($document->getElementsByTagName('input') as $input) {
        $fields[$input->getAttribute('name')] = $input->getAttribute('value');
    }

    return $fields;
}

function stapleportCheckout(array $notice, string $key, string $suffix = '', array $server = [], string $query = '')
{
    unset($notice['name']);
    $notice['trade_status'] = 'CHECKOUT';
    $fields = stapleportSign($notice, $key);

    return test()->call('POST', '/gateway/stapleport/callback'.$query, $fields, [], [], $server + [
        'HTTP_X_COLLECT_CHECKOUT' => '1', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
    ], http_build_query($fields).$suffix);
}

beforeEach(function () {
    URL::forceScheme('https');
    URL::forceRootUrl('https://panel.example.org');
    Http::preventStrayRequests();
    Event::fake([InvoicePaid::class]);
    $this->key = bin2hex(random_bytes(32));
    stapleportConfigure([
        'active' => '1', 'origin' => 'https://pay.example.org', 'pid' => '72',
        'secret_key' => $this->key, 'sandbox' => '0',
    ]);
    $this->gateway = app(ModuleRegistry::class)->getGatewayModule('stapleport');
    expect($this->gateway)->toBeInstanceOf(StapleportModule::class);
    $this->invoice = Invoice::factory()->create([
        'subtotal' => 15, 'total' => 15, 'credit' => 2.50,
        'source_currency' => 'USD', 'billing_currency' => 'USD', 'exchange_rate' => 1,
    ]);
    $this->html = $this->gateway->getPaymentForm($this->invoice);
    $this->fields = stapleportFields($this->html);
    $this->notice = [
        'pid' => '72', 'type' => 'usdt', 'trade_no' => bin2hex(random_bytes(16)),
        'out_trade_no' => $this->fields['out_trade_no'], 'trade_status' => 'TRADE_SUCCESS',
        'money' => '12.50', 'name' => 'PNLCS invoice',
    ];
    $this->url = '/gateway/stapleport/callback?'.http_build_query(stapleportSign($this->notice, $this->key));
    $this->order = [
        'code' => 1, 'pid' => 72, 'currency' => 'USDT', 'network' => 'bsc',
        'collect_status' => 'paid', 'status' => 1,
    ] + $this->notice;
});

test('Stapleport signs a stable hosted checkout for the USD balance without contacting the gateway', function () {
    expect($this->html)->toContain('method="post" action="https://pay.example.org/submit.php"')
        ->not->toContain($this->key)
        ->toBe($this->gateway->getPaymentForm($this->invoice->fresh()))
        ->and($this->fields)->toEqual(stapleportSign([
            'pid' => '72', 'type' => 'usdt', 'out_trade_no' => $this->notice['out_trade_no'],
            'money' => '12.50', 'name' => 'PNLCS invoice',
            'notify_url' => 'https://panel.example.org/gateway/stapleport/callback',
            'return_url' => 'https://panel.example.org/client/invoices',
        ], $this->key))
        ->and($this->gateway->isTokenised())->toBeFalse()
        ->and($this->gateway->capture($this->invoice, 12.50)['success'])->toBeFalse()
        ->and($this->gateway->refund('test', 12.50)['success'])->toBeFalse();
    Http::assertNothingSent();
});

test('Stapleport queries both trade numbers and applies a confirmed payment only once', function () {
    Http::fake(['pay.example.org/api.php' => Http::response($this->order)]);
    $this->get($this->url)->assertOk()->assertContent('success');
    $this->get($this->url)->assertOk()->assertContent('success');

    $expected = stapleportSign([
        'act' => 'order', 'pid' => '72', 'trade_no' => $this->notice['trade_no'],
        'out_trade_no' => $this->notice['out_trade_no'],
    ], $this->key);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://pay.example.org/api.php' && $request->isForm()
        && $request->data() === $expected);
    expect($this->invoice->fresh()->status)->toBe('paid');
    $payment = Transaction::where('invoice_id', $this->invoice->id)->sole();
    expect($payment->transaction_id)->toBe($this->notice['trade_no'])
        ->and($payment->gateway)->toBe('stapleport')
        ->and($payment->amount_in)->toBe('12.50');
    Event::assertDispatchedTimes(InvoicePaid::class, 1);
});

test('a signed checkout reserves only one live order and never books a payment', function () {
    expect(ModuleCredential::where('module', 'stapleport')->exists())->toBeFalse();
    stapleportCheckout($this->notice, $this->key)->assertOk()->assertContent('payable');
    stapleportCheckout($this->notice, $this->key)->assertOk()->assertContent('payable');
    expect($this->gateway->getPaymentForm($this->invoice))->toBe($this->html);
    $record = ModuleCredential::where('module', 'stapleport')->sole();
    expect($record->getRawOriginal('value'))->not->toContain($this->key)
        ->and($record->toArray())->not->toHaveKey('value');
    $second = ['trade_no' => bin2hex(random_bytes(16))] + $this->notice;
    stapleportCheckout($second, $this->key)->assertOk()->assertContent('blocked');
    $this->get('/gateway/stapleport/callback?'.http_build_query(stapleportSign($second, $this->key)))->assertStatus(400);
    Http::assertNothingSent();
    Event::assertNotDispatched(InvoicePaid::class);
    expect(Transaction::where('invoice_id', $this->invoice->id)->exists())->toBeFalse();
});

test('preflight rejects ambiguous or unauthenticated input before reserving a checkout', function () {
    stapleportCheckout($this->notice, 'wrong')->assertStatus(400);
    stapleportCheckout($this->notice, $this->key, '&pid=72')->assertStatus(400);
    stapleportCheckout($this->notice, $this->key, '', ['HTTP_X_COLLECT_CHECKOUT' => '0'])->assertStatus(400);
    stapleportCheckout($this->notice, $this->key, '', ['CONTENT_TYPE' => 'text/plain'])->assertStatus(400);
    stapleportCheckout($this->notice, $this->key, '', [], '?pid=72')->assertStatus(400);
    stapleportCheckout(['type' => 'usdsp'] + $this->notice, $this->key)->assertStatus(400);
    stapleportCheckout(['money' => '15.00'] + $this->notice, $this->key)->assertOk()->assertContent('blocked');
    expect(ModuleCredential::where('module', 'stapleport')->exists())->toBeFalse();
    Http::assertNothingSent();
    Event::assertNotDispatched(InvoicePaid::class);
});

test('changed invoices cannot reopen a checkout or create a second order', function (array $change) {
    stapleportCheckout($this->notice, $this->key)->assertOk()->assertContent('payable');
    $this->invoice->fresh()->update($change);
    stapleportCheckout($this->notice, $this->key)->assertOk()->assertContent('blocked');
    expect($this->gateway->getPaymentForm($this->invoice))->toBe(e(__('stapleport::gateway.review')));
    Http::fake(['pay.example.org/api.php' => Http::response($this->order)]);
    $this->get($this->url)->assertStatus(409);
    expect(Transaction::where('invoice_id', $this->invoice->id)->exists())->toBeFalse();
    Event::assertNotDispatched(InvoicePaid::class);
})->with([
    [['credit' => 5]], [['status' => 'cancelled']], [['status' => 'paid']], [['billing_currency' => 'EUR']],
    [['payment_method' => 'stripe']], [['total' => 20]],
]);

test('credit or invoice ownership changed before the first checkout cannot authorize a stale form', function () {
    $this->invoice->update(['credit' => 5]);
    stapleportCheckout($this->notice, $this->key)->assertOk()->assertContent('blocked');
    $this->invoice->update(['credit' => 2.5, 'client_id' => Invoice::factory()->create()->client_id]);
    stapleportCheckout($this->notice, $this->key)->assertOk()->assertContent('blocked');
    expect(ModuleCredential::where('module', 'stapleport')->exists())->toBeFalse();
    Http::assertNothingSent();
});

test('rotation blocks new checkouts but a confirmed live notification uses its original encrypted settings', function () {
    stapleportCheckout($this->notice, $this->key)->assertOk()->assertContent('payable');
    $nextKey = bin2hex(random_bytes(32));
    stapleportConfigure(['sandbox' => '1', 'pid' => '73', 'secret_key' => $nextKey, 'origin' => 'https://test.example.org']);
    stapleportCheckout($this->notice, $this->key)->assertOk()->assertContent('blocked');
    stapleportCheckout(['pid' => '73', 'type' => 'usdsp'] + $this->notice, $nextKey)->assertOk()->assertContent('blocked');
    expect($this->gateway->getPaymentForm($this->invoice))->not->toContain('<form');
    $this->get('/gateway/stapleport/callback?'.http_build_query(stapleportSign($this->notice, $nextKey)))->assertStatus(400);
    Http::assertNothingSent();
    Http::fake(['pay.example.org/api.php' => Http::response($this->order)]);
    $this->get($this->url)->assertOk()->assertContent('success');
    $this->get($this->url)->assertOk()->assertContent('success');
    expect(Transaction::where('invoice_id', $this->invoice->id)->count())->toBe(1);
    Event::assertDispatchedTimes(InvoicePaid::class, 1);
});

test('a change of payment channel during remote confirmation blocks booking', function () {
    stapleportCheckout($this->notice, $this->key)->assertOk()->assertContent('payable');
    Http::fake(function () {
        $this->invoice->update(['payment_method' => 'paypal']);

        return Http::response($this->order);
    });
    $this->get($this->url)->assertStatus(409);
    expect($this->invoice->fresh()->payment_method)->toBe('paypal')
        ->and(Transaction::where('invoice_id', $this->invoice->id)->exists())->toBeFalse();
    Event::assertNotDispatched(InvoicePaid::class);
});

test('Stapleport rejects malformed, ambiguous and misbound notifications before querying', function () {
    $this->get($this->url.'&pid=72')->assertStatus(400);
    $this->get(str_replace('12.50', '12.51', $this->url))->assertStatus(400);
    $this->post($this->url)->assertStatus(400);
    foreach ([
        ['money' => '12.51'], ['pid' => '73'], ['type' => 'usdsp'], ['trade_status' => 'pending'],
        ['out_trade_no' => 'pnlcs-'.$this->invoice->id.'-'.str_repeat('a', 32)],
    ] as $change) {
        $this->get('/gateway/stapleport/callback?'.http_build_query(stapleportSign($change + $this->notice, $this->key)))
            ->assertStatus(400);
    }
    Http::assertNothingSent();
    Event::assertNotDispatched(InvoicePaid::class);
});

test('Stapleport needs a matching live paid order', function (array $change) {
    Http::fake(['pay.example.org/api.php' => Http::response($change + $this->order)]);
    $this->get($this->url)->assertStatus(503)->assertContent('fail');
    expect($this->invoice->fresh()->amountDue())->toBe(12.5);
    Event::assertNotDispatched(InvoicePaid::class);
})->with([
    [['status' => 0]], [['collect_status' => 'expired']], [['network' => 'sp-testnet']],
    [['currency' => 'USDSP']], [['type' => 'usdsp']], [['money' => '13.00']], [['pid' => 73]],
    [['out_trade_no' => 'different']], [['trade_no' => str_repeat('1', 32)]],
]);

test('Stapleport refuses a stale invoice without booking credit', function (array $change) {
    $this->invoice->update($change);
    Http::fake(['pay.example.org/api.php' => Http::response($this->order)]);
    $this->get($this->url)->assertStatus(409);
    expect(Transaction::where('invoice_id', $this->invoice->id)->count())->toBe(0);
    Event::assertNotDispatched(InvoicePaid::class);
})->with([
    [['credit' => 5]], [['status' => 'cancelled']], [['billing_currency' => 'EUR']],
    [['source_currency' => 'EUR']], [['exchange_rate' => 2]],
]);

test('Stapleport sandbox can display checkout but can never settle an invoice', function () {
    stapleportConfigure(['sandbox' => '1']);
    $fields = stapleportFields($this->gateway->getPaymentForm($this->invoice));
    expect($fields['type'])->toBe('usdsp')->and($fields['out_trade_no'])->not->toBe($this->notice['out_trade_no']);
    $testOrder = ['type' => $fields['type'], 'out_trade_no' => $fields['out_trade_no']] + $this->notice;
    stapleportCheckout($testOrder, $this->key)->assertOk()->assertContent('payable');
    expect(ModuleCredential::where('module', 'stapleport')->exists())->toBeFalse();
    $this->get('/gateway/stapleport/callback?'.http_build_query(stapleportSign($testOrder, $this->key)))->assertStatus(400);
    $this->get($this->url)->assertStatus(400);
    stapleportConfigure(['origin' => 'http://pay.example.org']);
    expect($this->gateway->getPaymentForm($this->invoice))->not->toContain('<form');
    Http::assertNothingSent();
    Event::assertNotDispatched(InvoicePaid::class);
});

test('Stapleport rejects a transaction already used for another invoice', function () {
    Transaction::factory()->create([
        'gateway' => 'stapleport', 'transaction_id' => $this->notice['trade_no'],
        'amount_in' => 12.50, 'invoice_id' => Invoice::factory()->create()->id,
    ]);
    Http::fake(['pay.example.org/api.php' => Http::response($this->order)]);
    $this->get($this->url)->assertStatus(409);
    expect($this->invoice->fresh()->amountDue())->toBe(12.5);
    Event::assertNotDispatched(InvoicePaid::class);
});

test('Stapleport lets the gateway retry a failed query without following redirects', function () {
    Http::fake(['pay.example.org/api.php' => Http::sequence()
        ->push('', 302, ['Location' => 'https://other.example.org/'])
        ->push('unavailable', 503)
        ->push($this->order),
    ]);
    $this->get($this->url)->assertStatus(503);
    $this->get($this->url)->assertStatus(503);
    Event::assertNotDispatched(InvoicePaid::class);
    $this->get($this->url)->assertOk()->assertContent('success');
    Event::assertDispatchedTimes(InvoicePaid::class, 1);
});

test('the discovered gateway loads all labels from the module folder', function (string $locale) {
    app()->setLocale($locale);
    $labels = require base_path("modules/Gateways/Stapleport/lang/{$locale}/gateway.php");
    $fields = $this->gateway->getConfigFields();
    expect(array_column($fields, 'label'))->toBe([$labels['origin'], $labels['pid'], $labels['key'], $labels['sandbox']])
        ->and($fields[3]['default'])->toBe('1')
        ->and($this->gateway->refund('test', 1)['message'])->toBe($labels['refund']);
    foreach ($labels as $name => $label) {
        expect(__("stapleport::gateway.{$name}"))->toBe($label);
    }
})->with(['en', 'de', 'pl', 'tr', 'zh']);

if (getenv('STAPLEPORT_EPAY_PATH')) {
    test('PNLCS and EPay on loopback retain one order and recheck the balance', function (string $scenario) {
        $process = proc_open(['node', __DIR__.'/epay-bridge.mjs'], [['pipe', 'r'], ['pipe', 'w']], $pipes);
        stream_set_timeout($pipes[1], 10);
        $write = fn ($data) => fwrite($pipes[0], json_encode($data, JSON_THROW_ON_ERROR)."\n");
        $read = fn () => json_decode(fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
        try {
            $write(['fields' => $this->fields, 'key' => $this->key, 'scenario' => $scenario]);
            Http::fake(function ($request) use ($read, $write) {
                expect($request->url())->toBe('https://pay.example.org/api.php');
                $write($request->data());

                return Http::response($read());
            });
            while (true) {
                $event = $read();
                if ($event['type'] === 'ok') {
                    break;
                }
                if ($event['type'] === 'preflight') {
                    parse_str($event['body'], $fields);
                    $response = $this->call('POST', '/gateway/stapleport/callback', $fields, [], [], [
                        'HTTP_X_COLLECT_CHECKOUT' => '1', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                    ], $event['body']);
                    $write($response->assertOk()->getContent());
                } elseif ($event['type'] === 'seen' && $scenario === 'stale') {
                    $this->invoice->update(['credit' => 5]);
                } elseif ($event['type'] === 'callback') {
                    $this->get($event['path'])->assertOk()->assertContent('success');
                    $write($this->get($event['path'])->assertOk()->getContent());
                }
            }
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            $exit = proc_close($process);
        }
        expect($exit)->toBe(0);
        $count = $scenario === 'stale' ? 0 : 1;
        expect(Transaction::where('invoice_id', $this->invoice->id)->count())->toBe($count);
        Event::assertDispatchedTimes(InvoicePaid::class, $count);
    })->with(['stale', 'partial']);
}
