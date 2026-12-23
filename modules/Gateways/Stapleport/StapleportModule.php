<?php

namespace Modules\Gateways\Stapleport;

use App\Contracts\GatewayModuleInterface;
use App\Models\GatewaySettings;
use App\Models\Invoice;
use App\Models\ModuleCredential;
use App\Models\Transaction;
use App\Services\PaymentFeeService;
use App\Services\PaymentService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * @phpstan-type Settings array{origin:string, pid:string, sandbox:string, secret_key:string}
 * @phpstan-type Binding array{config:Settings, method:?string, reference:string, trade:string}
 * @phpstan-type Reply array{success:bool, response:string, http_status?:int}
 */
class StapleportModule implements GatewayModuleInterface
{
    private const OK = ['success' => true, 'response' => 'success'];

    private const INVALID = ['success' => false, 'response' => 'fail', 'http_status' => 400];

    private const CONFLICT = ['success' => false, 'response' => 'fail', 'http_status' => 409];

    private const BLOCKED = ['success' => false, 'response' => 'blocked', 'http_status' => 200];

    public function __construct()
    {
        app('translator')->addNamespace('stapleport', __DIR__.'/lang');
    }

    public function getModuleName(): string
    {
        return 'Stapleport Collect';
    }

    public function isTokenised(): bool
    {
        return false;
    }

    /** @return list<array<string, string|bool>> */
    public function getConfigFields(): array
    {
        return [
            ['name' => 'origin', 'label' => __('stapleport::gateway.origin'), 'type' => 'text', 'required' => true],
            ['name' => 'pid', 'label' => __('stapleport::gateway.pid'), 'type' => 'text', 'required' => true],
            ['name' => 'secret_key', 'label' => __('stapleport::gateway.key'), 'type' => 'password', 'required' => true],
            ['name' => 'sandbox', 'label' => __('stapleport::gateway.sandbox'), 'type' => 'yesno', 'default' => '1'],
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{success:bool, message:string}
     */
    public function capture(Invoice $invoice, float $amount, array $params = []): array
    {
        return ['success' => false, 'message' => __('stapleport::gateway.hosted')];
    }

    /** @return array{success:bool, message:string} */
    public function refund(string $transactionId, float $amount): array
    {
        return ['success' => false, 'message' => __('stapleport::gateway.refund')];
    }

    public function getPaymentForm(Invoice $invoice): string
    {
        $current = $invoice->fresh();
        if (! $current || $current->client_id !== $invoice->client_id) {
            return e(__('stapleport::gateway.unavailable'));
        }
        $invoice = $current;
        $config = $this->settings();
        $money = $this->payableAmount($invoice);
        $notify = route('gateway.callback', 'stapleport');
        $return = route('client.invoices.index');
        $binding = $this->binding((string) $invoice->id);
        if ($binding && (! $config || ! $money || $binding['config'] !== $config
            || $binding['method'] !== $invoice->payment_method
            || $binding['reference'] !== $this->reference($config, $invoice, $money))) {
            return e(__('stapleport::gateway.review'));
        }
        if (! $config || ! $money || ! str_starts_with($notify, 'https://') || ! str_starts_with($return, 'https://')) {
            return e(__('stapleport::gateway.unavailable'));
        }

        $test = $config['sandbox'] === '1';
        $fields = $this->signed([
            'pid' => $config['pid'],
            'type' => $test ? 'usdsp' : 'usdt',
            'out_trade_no' => $this->reference($config, $invoice, $money),
            'name' => 'PNLCS invoice',
            'money' => $money,
            'notify_url' => $notify,
            'return_url' => $return,
        ], $config['secret_key']);

        $html = '<form method="post" action="'.e($config['origin']).'/submit.php">';
        foreach ($fields as $key => $value) {
            $html .= '<input type="hidden" name="'.$key.'" value="'.e($value).'">';
        }
        $label = $test ? __('stapleport::gateway.test', ['amount' => $money]) : __('stapleport::gateway.pay', ['amount' => $money]);

        return $html.'<button type="submit" class="btn btn-primary">'.e($label).'</button></form>';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Reply
     */
    public function processWebhook(array $data): array
    {
        unset($data['_raw_payload'], $data['_headers']);
        $checkout = request()->isMethod('POST');
        if (! $this->validEnvelope($data, $checkout)) {
            return self::INVALID;
        }

        $id = explode('-', $data['out_trade_no'])[1];
        $binding = $this->binding($id);
        $config = $binding['config'] ?? $this->settings();
        if (! $config || ! $this->authenticated($config, $data)) {
            if ($checkout && $binding && ($active = $this->settings()) && $this->authenticated($active, $data)) {
                return self::BLOCKED;
            }

            return self::INVALID;
        }
        if ($checkout) {
            return $this->checkCheckout($id, $config, $data);
        }

        $invoice = Invoice::find($id);
        if ($config['sandbox'] !== '0' || ! $invoice || ! $this->matchesOrder($invoice, $binding, $config, $data)) {
            return self::INVALID;
        }

        if (! $this->confirmed($config, $data)) {
            return ['success' => false, 'response' => 'fail', 'http_status' => 503];
        }

        // Keep the remote query outside the lock and re-check the invoice before recording.
        return DB::transaction(function () use ($id, $config, $data) {
            $invoice = Invoice::whereKey($id)->lockForUpdate()->first();
            $binding = $this->binding($id);
            if (! $invoice || ! $this->matchesOrder($invoice, $binding, $config, $data)) {
                return self::CONFLICT;
            }
            $payment = Transaction::where('gateway', 'stapleport')->where('transaction_id', $data['trade_no'])->first();
            if ($payment) {
                return $payment->invoice_id === $invoice->id && $payment->client_id === $invoice->client_id
                    && (string) $payment->amount_in === $data['money'] ? self::OK : self::CONFLICT;
            }
            if ($this->payableAmount($invoice) !== $data['money'] || ($binding && $binding['method'] !== $invoice->payment_method)) {
                return self::CONFLICT;
            }

            $amount = (float) $data['money'];
            $result = app(PaymentService::class)->applyPayment($invoice, 'stapleport', $data['trade_no'], $amount, [
                'require_payable' => true,
                'expected_balance' => $amount,
            ]);

            return $result['success'] ? self::OK : self::CONFLICT;
        });
    }

    /**
     * @param  Settings  $config
     * @param  array<string, string>  $data
     * @return Reply
     */
    private function checkCheckout(string $id, array $config, array $data): array
    {
        return DB::transaction(function () use ($id, $config, $data) {
            $invoice = Invoice::whereKey($id)->lockForUpdate()->first();
            $binding = $this->binding($id);
            if (! $invoice || $this->settings() !== $config || $this->payableAmount($invoice) !== $data['money']
                || ! $this->matchesOrder($invoice, $binding, $config, $data)
                || ($binding && $binding['method'] !== $invoice->payment_method)) {
                return self::BLOCKED;
            }

            // The host renders all tabs. Only the first signed live checkout reserves an order.
            if (! $binding && $config['sandbox'] === '0') {
                ModuleCredential::create($this->selector($id) + ['value' => json_encode([
                    'config' => $config, 'method' => $invoice->payment_method,
                    'reference' => $data['out_trade_no'], 'trade' => $data['trade_no'],
                ], JSON_THROW_ON_ERROR)]);
            }

            return ['success' => true, 'response' => 'payable'];
        });
    }

    /** @return array<string, string> */
    private function selector(string $id): array
    {
        return ['owner_type' => 'invoice', 'owner_id' => $id, 'module' => 'stapleport', 'key' => 'live_checkout'];
    }

    /** @return Binding|null */
    private function binding(string $id): ?array
    {
        $credential = ModuleCredential::where($this->selector($id))->first();

        return $credential ? json_decode($credential->value, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    /**
     * @param  Binding|null  $binding
     * @param  Settings  $config
     * @param  array<string, string>  $data
     */
    private function matchesOrder(Invoice $invoice, ?array $binding, array $config, array $data): bool
    {
        return hash_equals($this->reference($config, $invoice, $data['money']), $data['out_trade_no'])
            && (! $binding || ($binding['config'] === $config && $binding['reference'] === $data['out_trade_no']
                && $binding['trade'] === $data['trade_no']));
    }

    /** @return Settings|null */
    private function settings(): ?array
    {
        $settings = GatewaySettings::where('gateway', 'stapleport')->pluck('value', 'setting')->all();
        $origin = $settings['origin'] ?? '';
        if (($settings['active'] ?? '') !== '1' || ! in_array($settings['sandbox'] ?? '', ['0', '1'], true)
            || ! preg_match('~\Ahttps://[a-z0-9.-]+\.[a-z]{2,}\z~', $origin) || ! filter_var($origin, FILTER_VALIDATE_URL)
            || ! preg_match('/\A[1-9][0-9]{0,11}\z/', $settings['pid'] ?? '')
            || ! preg_match('/\A[!-~]{32,128}\z/', $settings['secret_key'] ?? '')) {
            return null;
        }

        return ['origin' => $origin, 'pid' => $settings['pid'], 'sandbox' => $settings['sandbox'], 'secret_key' => $settings['secret_key']];
    }

    private function payableAmount(Invoice $invoice): ?string
    {
        if ($invoice->source_currency !== 'USD' || ($invoice->billing_currency ?? 'USD') !== 'USD'
            || (float) ($invoice->exchange_rate ?? 1) !== 1.0
            || ! in_array(strtolower($invoice->status), ['unpaid', 'partially_paid', 'overdue'], true)
            || ($invoice->payment_method !== 'stapleport' && app(PaymentFeeService::class)->openLine($invoice))) {
            return null;
        }
        $due = $invoice->amountDue();

        return $due >= 0.01 && $due < 1e12 ? number_format($due, 2, '.', '') : null;
    }

    /** @param  Settings  $config */
    private function reference(array $config, Invoice $invoice, string $money): string
    {
        $order = implode('|', [$config['origin'], $config['pid'], $config['sandbox'], $invoice->id,
            $invoice->client_id, $invoice->getRawOriginal('created_at'), $money]);

        return 'pnlcs-'.$invoice->id.'-'.substr(hash_hmac('sha256', $order, $config['secret_key']), 0, 32);
    }

    /**
     * @param  array<string, string>  $fields
     * @return array<string, string>
     */
    private function signed(array $fields, string $key): array
    {
        ksort($fields, SORT_STRING);
        $pairs = [];
        foreach ($fields as $field => $value) {
            $pairs[] = $field.'='.$value;
        }

        return $fields + ['sign' => md5(implode('&', $pairs).$key), 'sign_type' => 'MD5'];
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @phpstan-assert-if-true array<string, string> $data
     */
    private function validEnvelope(array $data, bool $checkout): bool
    {
        $query = request()->server('QUERY_STRING', '');
        if ($checkout) {
            if ($query !== '' || request()->header('X-Collect-Checkout') !== '1'
                || request()->getContentTypeFormat() !== 'form' || count($data) !== 8
                || ($data['trade_status'] ?? null) !== 'CHECKOUT') {
                return false;
            }
        } elseif (! request()->isMethod('GET') || count($data) !== 9
            || ($data['name'] ?? null) !== 'PNLCS invoice' || ($data['trade_status'] ?? null) !== 'TRADE_SUCCESS') {
            return false;
        }

        return $this->matchesFields($data, $checkout ? request()->getContent() : $query)
            && ($data['sign_type'] ?? null) === 'MD5'
            && preg_match('/\A[0-9a-f]{32}\z/', $data['trade_no'] ?? '')
            && preg_match('/\Apnlcs-[1-9][0-9]{0,19}-[0-9a-f]{32}\z/', $data['out_trade_no'] ?? '')
            && preg_match('/\A(0|[1-9][0-9]{0,11})\.[0-9]{2}\z/', $data['money'] ?? '');
    }

    /**
     * @param  Settings  $config
     * @param  array<string, string>  $data
     */
    private function authenticated(array $config, array $data): bool
    {
        $signature = $data['sign'] ?? '';
        unset($data['sign'], $data['sign_type']);

        return ($data['pid'] ?? null) === $config['pid']
            && ($data['type'] ?? null) === ($config['sandbox'] === '1' ? 'usdsp' : 'usdt')
            && hash_equals($this->signed($data, $config['secret_key'])['sign'], $signature);
    }

    /** @param  array<string, mixed>  $remaining */
    private function matchesFields(array $remaining, string $raw): bool
    {
        foreach (explode('&', $raw) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (($remaining[$key] ?? null) !== urldecode($value)) {
                return false;
            }
            unset($remaining[$key]);
        }

        return $remaining === [];
    }

    /**
     * @param  Settings  $config
     * @param  array<string, string>  $data
     */
    private function confirmed(array $config, array $data): bool
    {
        $query = $this->signed([
            'act' => 'order',
            'pid' => $config['pid'],
            'out_trade_no' => $data['out_trade_no'],
            'trade_no' => $data['trade_no'],
        ], $config['secret_key']);

        try {
            $response = Http::asForm()->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->post($config['origin'].'/api.php', $query);
        } catch (ConnectionException) {
            return false;
        }

        $order = $response->json();
        if (! $response->ok() || ! is_array($order)) {
            return false;
        }

        $expected = [
            'code' => 1, 'pid' => (int) $config['pid'], 'status' => 1, 'collect_status' => 'paid',
            'type' => 'usdt', 'currency' => 'USDT', 'network' => 'bsc', 'name' => $data['name'],
            'out_trade_no' => $data['out_trade_no'], 'trade_no' => $data['trade_no'], 'money' => $data['money'],
        ];
        foreach ($expected as $key => $value) {
            if (($order[$key] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }
}
