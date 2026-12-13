<?php

namespace App\Services\Platform;

use App\Actions\Platform\ProvisionTenant;
use App\Jobs\PlatformSyncInvoiceJob;
use App\Models\PlatformInvoice;
use App\Models\PlatformNotification;
use App\Models\PlatformSetting;
use App\Models\PlatformTenant;
use App\Models\Subscription;
use App\Services\Platform\Efi\EfiClient;
use App\Services\Platform\Efi\EfiConnectionCheck;
use App\Services\Platform\Efi\EfiSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Subscriptions of the platform charged through Efí Bank: a Pix charge with a due date (when the
 * owner set the Pix key and the certificate of the Efí application) or, for customers who choose
 * it, a boleto with a Pix QR code ("Bolix"). Without Efí, the "manual" provider issues the same
 * invoices and the owner confirms each payment.
 *
 * - Checkout: an invoice for the first period is issued as an Efí charge; the plan starts when it is paid.
 * - Renewal: at the end of each period an invoice with the next period and the usage overage of the
 *   closed period is issued, due in `platform.billing.due_days`; unpaid invoices make the tenant
 *   past due and TenantLifecycle suspends it after 7 days and stops it after 30 days.
 * - Upgrades are charged pro rata and applied when paid; downgrades and interval changes apply on
 *   the next renewal; cancellation ends the subscription at the end of the period. Courtesy
 *   accounts renew without invoices.
 * - Payment confirmation comes from the Efí notifications (re-checked through the API, never
 *   trusted as is) and from a periodic reconciliation of the open invoices.
 * - No charge is created twice and no payment is lost: each attempt is written down before Efí is
 *   called (metadata pending_refs, the txid of the Pix charge; boleto_pending_since, when the first
 *   boleto was asked for). When the answer is lost, the charge is looked for at Efí and used; a
 *   notice of a charge that is not the current one of its invoice settles it, cancels the
 *   duplicate or records a double payment (syncReference).
 */
class PlatformBilling
{
    public const PROVIDER = 'efi';

    /**
     * Status of a boleto (Cobranças API) or of a Pix charge (status of the cobv) once it is paid.
     */
    public const PAID_STATUSES = ['paid', 'settled', 'CONCLUIDA'];

    public const VOID_STATUSES = ['canceled', 'expired', 'REMOVIDA_PELO_USUARIO_RECEBEDOR', 'REMOVIDA_PELO_PSP'];

    /**
     * Boleto not paid by its due date (it can still be paid until it is written off).
     */
    public const OVERDUE_STATUSES = ['unpaid'];

    /**
     * How an invoice was issued at the bank (metadata "rail").
     */
    public const RAIL_PIX = 'pix';

    public const RAIL_BOLETO = 'boleto';

    private const MAX_ISSUE_ATTEMPTS = 5;

    /**
     * Provider "manual": same invoices and cycle, without the bank. The customer pays by Pix or
     * transfer following the instructions of the operator, who marks the invoice as paid.
     */
    public const MANUAL = 'manual';

    public static function enabled(): bool
    {
        return in_array(config('platform.billing.provider', self::PROVIDER), [self::PROVIDER, self::MANUAL], true);
    }

    public static function isManual(): bool
    {
        return config('platform.billing.provider') === self::MANUAL;
    }

    public static function ready(): bool
    {
        return self::enabled() && (self::isManual() || EfiSettings::isConfigured());
    }

    public static function allowsSimulatedPayments(): bool
    {
        return self::enabled() && (bool) config('platform.billing.allow_simulated_payments', false);
    }

    public static function client(): EfiClient
    {
        return app(EfiClient::class);
    }

    public static function priceCents(?string $plan, ?string $interval): ?int
    {
        return PlanCatalog::priceCents($plan, $interval);
    }

    /**
     * "49.90", "49,90", "1.499,00", 1499.0 -> cents.
     */
    public static function toCents(mixed $value): ?int
    {
        if (is_int($value) || is_float($value)) {
            $cents = (int) round(((float) $value) * 100);

            return $cents > 0 ? $cents : null;
        }
        $text = (string) preg_replace('/[^\d,.]/', '', trim((string) $value));
        if ($text === '') {
            return null;
        }
        if (str_contains($text, ',') && str_contains($text, '.')) {
            $text = strrpos($text, ',') > strrpos($text, '.')
                ? str_replace(',', '.', str_replace('.', '', $text))
                : str_replace(',', '', $text);
        } elseif (str_contains($text, ',')) {
            $text = str_replace(',', '.', $text);
        }
        if (! is_numeric($text)) {
            return null;
        }
        $cents = (int) round(((float) $text) * 100);

        return $cents > 0 ? $cents : null;
    }

    public static function hasActivePlan(PlatformTenant $tenant): bool
    {
        return $tenant->hasPlan() && ! in_array($tenant->status, [PlatformTenant::STATUS_PENDING, PlatformTenant::STATUS_CANCELLED], true);
    }

    /**
     * New subscription, upgrade (pro rata), or change scheduled for the next renewal.
     *
     * @return array{action: string, message: string, invoice: ?PlatformInvoice}
     */
    public static function subscribe(PlatformTenant $tenant, string $plan, string $interval): array
    {
        $interval = $interval === PlanCatalog::INTERVAL_YEARLY ? PlanCatalog::INTERVAL_YEARLY : PlanCatalog::INTERVAL_MONTHLY;
        $price = self::priceCents($plan, $interval);
        if (is_null($price) || data_get(PlanCatalog::get($plan), 'contact_sales')) {
            throw new \RuntimeException(__('This plan is not available for self-service checkout.'));
        }
        if (! BillingProfile::isComplete($tenant)) {
            throw new \RuntimeException(__('Fill in the billing details first.'));
        }

        if (! self::hasActivePlan($tenant)) {
            self::voidOpenInvoices($tenant, PlatformInvoice::TYPE_SUBSCRIPTION);
            $start = CarbonImmutable::now();
            $invoice = self::createInvoice($tenant, PlatformInvoice::TYPE_SUBSCRIPTION, $plan, $interval, $start, self::periodEnd($start, $interval), [
                self::planLine($plan, $interval, $price),
            ]);
            self::issue($invoice);

            return ['action' => 'checkout', 'message' => self::isManual() ? __('Invoice issued. Follow the payment instructions to activate the plan.') : __('Invoice issued. Pay with Pix or boleto to activate the plan.'), 'invoice' => $invoice->fresh()];
        }

        $currentInterval = $tenant->billing_interval ?: PlanCatalog::INTERVAL_MONTHLY;
        if ($plan === $tenant->plan && $interval === $currentInterval) {
            $tenant->update(['pending_plan' => null, 'pending_interval' => null, 'cancel_at_period_end' => false]);
            self::syncCoolifySubscription($tenant->fresh());

            return ['action' => 'kept', 'message' => __('You are already on this plan.'), 'invoice' => null];
        }

        $currentPrice = (int) self::priceCents($tenant->plan, $currentInterval);
        if ($interval === $currentInterval && $price > $currentPrice && $tenant->current_period_end?->isFuture()) {
            $amount = self::proratedDifference($tenant, $currentPrice, $price);
            if ($amount < (int) config('platform.billing.min_charge_cents', 250)) {
                $tenant->update(['plan' => $plan, 'pending_plan' => null, 'pending_interval' => null]);
                audit_log('platform.plan.upgraded', $tenant, ['plan' => $plan, 'charged_cents' => 0], $tenant->team_id);

                return ['action' => 'upgraded', 'message' => __('Plan changed.'), 'invoice' => null];
            }
            self::voidOpenInvoices($tenant, PlatformInvoice::TYPE_UPGRADE);
            $invoice = self::createInvoice($tenant, PlatformInvoice::TYPE_UPGRADE, $plan, $interval, CarbonImmutable::now(), $tenant->current_period_end->toImmutable(), [[
                'code' => 'upgrade',
                'description' => __('Upgrade to :plan (proportional to the rest of the period)', ['plan' => PlanCatalog::get($plan)['name'] ?? $plan]),
                'quantity' => 1,
                'unit' => 'proration',
                'amount_cents' => $amount,
            ]]);
            self::issue($invoice);

            return ['action' => 'upgrade', 'message' => __('Pay the proportional difference to switch to the new plan now.'), 'invoice' => $invoice->fresh()];
        }

        $tenant->update(['pending_plan' => $plan, 'pending_interval' => $interval, 'cancel_at_period_end' => false]);
        audit_log('platform.plan.change_scheduled', $tenant, ['plan' => $plan, 'interval' => $interval], $tenant->team_id);

        return [
            'action' => 'scheduled',
            'message' => __('The change takes effect on the next renewal (:date).', ['date' => $tenant->current_period_end?->format('d/m/Y') ?? '-']),
            'invoice' => null,
        ];
    }

    public static function cancelAtPeriodEnd(PlatformTenant $tenant, bool $cancel = true): void
    {
        $tenant->update(['cancel_at_period_end' => $cancel, 'pending_plan' => $cancel ? null : $tenant->pending_plan]);
        self::syncCoolifySubscription($tenant->fresh());
        audit_log($cancel ? 'platform.subscription.cancel_requested' : 'platform.subscription.resumed', $tenant, [], $tenant->team_id);
    }

    public static function proratedDifference(PlatformTenant $tenant, int $currentPrice, int $newPrice): int
    {
        $start = $tenant->current_period_start?->getTimestamp() ?? now()->getTimestamp();
        $end = $tenant->current_period_end?->getTimestamp() ?? now()->getTimestamp();
        $total = max(1, $end - $start);
        $remaining = max(0, min($total, $end - now()->getTimestamp()));

        return (int) round(max(0, $newPrice - $currentPrice) * $remaining / $total);
    }

    public static function periodEnd(CarbonInterface $start, string $interval): CarbonImmutable
    {
        $start = CarbonImmutable::instance($start);

        return $interval === PlanCatalog::INTERVAL_YEARLY ? $start->addYearNoOverflow() : $start->addMonthNoOverflow();
    }

    /**
     * @return array{code: string, description: string, quantity: int, unit: string, amount_cents: int}
     */
    public static function planLine(string $plan, string $interval, int $price): array
    {
        return [
            'code' => 'plan',
            'description' => __('Plan :plan (:interval)', [
                'plan' => PlanCatalog::get($plan)['name'] ?? $plan,
                'interval' => $interval === PlanCatalog::INTERVAL_YEARLY ? __('yearly') : __('monthly'),
            ]),
            'quantity' => 1,
            'unit' => $interval,
            'amount_cents' => $price,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public static function createInvoice(PlatformTenant $tenant, string $type, string $plan, string $interval, CarbonInterface $start, CarbonInterface $end, array $lines): PlatformInvoice
    {
        $lines = array_values(array_filter($lines, fn (array $line) => ($line['code'] ?? '') === 'plan' || (int) ($line['amount_cents'] ?? 0) > 0));
        $invoice = PlatformInvoice::create([
            'team_id' => $tenant->team_id,
            'type' => $type,
            'provider' => self::PROVIDER,
            'plan' => $plan,
            'billing_interval' => $interval,
            'period_start' => $start,
            'period_end' => $end,
            'amount_cents' => array_sum(array_map(fn (array $line) => (int) $line['amount_cents'], $lines)),
            'currency' => 'brl',
            'status' => PlatformInvoice::STATUS_OPEN,
            'lines' => $lines,
            'due_date' => now()->addDays(max(1, (int) config('platform.billing.due_days', 5)))->toDateString(),
        ]);
        $invoice->forceFill(['number' => 'HR'.str_pad(strtoupper(base_convert((string) $invoice->id, 10, 36)), 8, '0', STR_PAD_LEFT)])->save();
        audit_log('platform.invoice.created', $invoice, ['type' => $type, 'plan' => $plan, 'amount_cents' => $invoice->amount_cents], $tenant->team_id, 'system');

        return $invoice;
    }

    /**
     * Registers the invoice at Efí: a Pix charge, or a boleto with Pix for customers who chose it.
     */
    public static function issue(PlatformInvoice $invoice): PlatformInvoice
    {
        if ($invoice->status === PlatformInvoice::STATUS_PAID) {
            return $invoice;
        }
        if ($invoice->amount_cents <= 0) {
            self::markPaid($invoice, 0, 'NONE');

            return $invoice->fresh();
        }
        if (self::isManual()) {
            return self::issueManually($invoice);
        }
        // A charge an earlier attempt created, whose answer was lost, is used instead of a new one.
        if ($recovered = self::recoverPendingCharge($invoice)) {
            return $recovered;
        }
        $tenant = PlatformTenant::forTeam($invoice->team_id);
        if (BillingProfile::methodOf($tenant) === BillingProfile::PIX) {
            return self::issuePix($invoice, $tenant);
        }

        return self::issueBoleto($invoice, $tenant);
    }

    /**
     * Boleto with a Pix QR code ("Bolix", API Cobranças): name, CPF/CNPJ and phone of the payer,
     * no address. The barcode, the Pix code and the PDF come back at once.
     */
    private static function issueBoleto(PlatformInvoice $invoice, PlatformTenant $tenant): PlatformInvoice
    {
        $billing = (array) config('platform.billing', []);
        $configurations = [
            // 200 = 2%; up to 10%.
            'fine' => (int) round(min(10, max(0, (float) ($billing['fine_percent'] ?? 0))) * 100),
            // Per day: 33 = 0,033% (1% a month); up to 0,33% a day.
            'interest' => (int) round(min(0.33, max(0, (float) ($billing['interest_percent_month'] ?? 0)) / 30) * 1000),
        ];
        $payload = [
            'items' => [[
                'name' => Str::limit(config('platform.name').' - '.self::describe($invoice), 255, ''),
                'value' => (int) $invoice->amount_cents,
                'amount' => 1,
            ]],
            'metadata' => [
                'custom_id' => (string) $invoice->number,
                'notification_url' => EfiSettings::notificationUrl(),
            ],
            'payment' => [
                'banking_billet' => [
                    'expire_at' => $invoice->due_date->toDateString(),
                    'customer' => BillingProfile::boletoCustomer($tenant),
                    'configurations' => array_merge($configurations, ['days_to_write_off' => max(0, min(120, (int) ($billing['cancel_after_days'] ?? 30)))]),
                    'message' => Str::limit(__('Period').': '.$invoice->period_start->format('d/m/Y').' - '.$invoice->period_end->format('d/m/Y').' - '.$invoice->number, 100, ''),
                ],
            ],
        ];

        // Written down before Efí is called: a boleto whose answer is lost is found by the custom_id
        // of the invoice, created from this time on (kept from the first attempt not yet answered).
        $metadata = (array) $invoice->metadata;
        $markedNow = blank($metadata['boleto_pending_since'] ?? null);
        if ($markedNow) {
            $invoice->forceFill(['metadata' => [...$metadata, 'boleto_pending_since' => now()->toIso8601String()]])->save();
        }
        try {
            $data = self::client()->createBoleto($payload);
        } catch (\Throwable $e) {
            $found = EfiClient::outcomeUnknown($e) ? self::pendingBoletos($invoice) : [];
            if ($found !== []) {
                return self::adoptRecovered($invoice, $found);
            }
            // A refusal (4xx) created nothing: there is no boleto to look for.
            self::recordIssueFailure($invoice, $e, $markedNow && EfiClient::refused($e) ? ['boleto_pending_since'] : []);
            throw $e;
        }

        return self::adopt($invoice, self::RAIL_BOLETO, (string) $data['charge_id'], $data, recovered: false);
    }

    /**
     * Payment data of a boleto from the answers of the Cobranças API ("data" of the one-step
     * charge or of the charge itself).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private static function boletoDetails(array $data): array
    {
        $billet = (array) (data_get($data, 'payment.banking_billet') ?? []);

        return array_filter([
            'linha_digitavel' => data_get($data, 'barcode') ?? data_get($billet, 'barcode'),
            'pix_copia_e_cola' => data_get($data, 'pix.qrcode') ?? data_get($billet, 'pix.qrcode'),
            'boleto_url' => data_get($data, 'pdf.charge') ?? data_get($billet, 'pdf.charge') ?? data_get($data, 'billet_link') ?? data_get($billet, 'link') ?? data_get($data, 'link'),
        ], fn ($value) => is_string($value) && $value !== '');
    }

    /**
     * Pix charge with a due date ("cobv"): the QR code comes back at once, the payment is
     * confirmed by the Pix webhook of the key and by the reconciliation.
     */
    private static function issuePix(PlatformInvoice $invoice, PlatformTenant $tenant): PlatformInvoice
    {
        $billing = (array) config('platform.billing', []);
        $txid = self::newTxid($invoice);
        $value = ['original' => number_format($invoice->amount_cents / 100, 2, '.', '')];
        if (($fine = (float) ($billing['fine_percent'] ?? 0)) > 0) {
            // Modalidade 2: percentage of the value.
            $value['multa'] = ['modalidade' => 2, 'valorPerc' => number_format($fine, 2, '.', '')];
        }
        if (($interest = (float) ($billing['interest_percent_month'] ?? 0)) > 0) {
            // Modalidade 3: percentage per month, calendar days.
            $value['juros'] = ['modalidade' => 3, 'valorPerc' => number_format($interest, 2, '.', '')];
        }
        $payload = [
            'calendario' => [
                'dataDeVencimento' => $invoice->due_date->toDateString(),
                'validadeAposVencimento' => max(0, min(60, (int) ($billing['cancel_after_days'] ?? 30))),
            ],
            'devedor' => BillingProfile::debtor($tenant),
            'valor' => $value,
            'chave' => (string) EfiSettings::pixKey(),
            'solicitacaoPagador' => Str::limit(config('platform.name').' - '.self::describe($invoice).' - '.$invoice->number, 140, ''),
        ];

        // Written down before Efí is called: a charge whose answer is lost is found by its txid.
        $metadata = (array) $invoice->metadata;
        $invoice->forceFill(['metadata' => [...$metadata, 'pending_refs' => array_values(array_unique([...(array) ($metadata['pending_refs'] ?? []), $txid]))]])->save();
        try {
            $charge = self::client()->createDueCharge($txid, $payload);
        } catch (\Throwable $e) {
            $found = null;
            if (EfiClient::outcomeUnknown($e)) {
                try {
                    $found = self::pendingPixCharge($txid);
                } catch (\Throwable $lookup) {
                    report($lookup);
                }
            }
            if ($found) {
                return self::adoptRecovered($invoice, [$found]);
            }
            // A refusal (4xx) created nothing: its txid is not looked for again.
            self::recordIssueFailure($invoice, $e, refusedTxid: EfiClient::refused($e) ? $txid : null);
            throw $e;
        }

        return self::adopt($invoice, self::RAIL_PIX, $txid, $charge, recovered: false);
    }

    /**
     * Identifier of a Pix charge: 26 to 35 letters and digits, new for every charge of the invoice.
     */
    private static function newTxid(PlatformInvoice $invoice): string
    {
        $prefix = (string) preg_replace('/[^A-Za-z0-9]/', '', (string) $invoice->number);

        return substr($prefix.Str::random(32), 0, 32);
    }

    /**
     * @param  array<int, string>  $forget  metadata keys of an attempt that created nothing
     * @param  string|null  $refusedTxid  txid of a Pix charge Efí refused: it is not looked for again
     */
    private static function recordIssueFailure(PlatformInvoice $invoice, \Throwable $e, array $forget = [], ?string $refusedTxid = null): void
    {
        $metadata = Arr::except((array) $invoice->metadata, $forget);
        if (! is_null($refusedTxid)) {
            $metadata = self::withPendingRefs($metadata, array_diff((array) ($metadata['pending_refs'] ?? []), [$refusedTxid]));
        }
        $metadata['issue_attempts'] = (int) ($metadata['issue_attempts'] ?? 0) + 1;
        $metadata['issue_error'] = Str::limit($e->getMessage(), 500);
        $invoice->forceFill(['metadata' => $metadata])->save();
        audit_log('platform.invoice.issue_failed', $invoice, ['error' => $metadata['issue_error']], $invoice->team_id, 'system');
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<int|string, mixed>  $refs
     * @return array<string, mixed>
     */
    private static function withPendingRefs(array $metadata, array $refs): array
    {
        $refs = array_values(array_unique(array_map('strval', $refs)));
        if ($refs === []) {
            unset($metadata['pending_refs']);

            return $metadata;
        }

        return [...$metadata, 'pending_refs' => $refs];
    }

    /**
     * Makes a charge at Efí the charge of the invoice: the one just created, or one found after its
     * answer was lost ($recovered). A recovered charge already paid settles the invoice at once.
     *
     * @param  array<string, mixed>  $data  answer of Efí for the charge
     * @param  array<int, string>  $findable  other charges of the invoice a notice may still name
     */
    private static function adopt(PlatformInvoice $invoice, string $rail, string $reference, array $data, bool $recovered, array $findable = [], ?int $amountPaidCents = null): PlatformInvoice
    {
        $metadata = (array) $invoice->metadata;
        $metadata['references'] = array_values(array_unique(array_map('strval', [...(array) ($metadata['references'] ?? []), ...$findable, $reference])));
        $metadata['rail'] = $rail;
        unset($metadata['issue_error'], $metadata['issue_attempts'], $metadata['pending_refs'], $metadata['boleto_pending_since']);
        $pix = $rail === self::RAIL_PIX;
        $invoice->forceFill([
            'provider' => self::PROVIDER,
            'provider_reference' => $reference,
            'provider_status' => (string) ($data['status'] ?? ($pix ? 'ATIVA' : 'waiting')),
            'status' => PlatformInvoice::STATUS_OPEN,
            'payment_details' => $pix
                ? array_filter(['txid' => $reference, 'pix_copia_e_cola' => (string) ($data['pixCopiaECola'] ?? '')], fn (string $value) => $value !== '')
                : self::boletoDetails($data),
            'metadata' => $metadata,
            'synced_at' => now(),
        ])->save();
        audit_log($recovered ? 'platform.invoice.recovered' : 'platform.invoice.issued', $invoice, ['reference' => $reference, 'rail' => $rail], $invoice->team_id, 'system');

        if ($recovered && self::isPaidStatus((string) $invoice->provider_status)) {
            return self::sync($invoice, $amountPaidCents);
        }
        if (! $recovered || self::hasPaymentData($invoice)) {
            self::notifyIssued($invoice);
        } else {
            // A boleto that could not be read: its barcode and Pix code come with the next reading,
            // which tells the customer.
            PlatformSyncInvoiceJob::dispatch($invoice->id);
        }

        return $invoice;
    }

    /**
     * At the start of an issue: charges that earlier attempts may have created without an answer.
     * Nothing found: null, and a new charge is created. When Efí could not say whether a Pix charge
     * of an earlier attempt exists, nothing is created, so it is not charged twice.
     */
    private static function recoverPendingCharge(PlatformInvoice $invoice): ?PlatformInvoice
    {
        [$found, $unchecked, $error] = self::pendingCharges($invoice);
        if ($found !== []) {
            return self::adoptRecovered($invoice, $found, $unchecked);
        }
        if ($error) {
            self::recordIssueFailure($invoice, $error);
            throw $error;
        }

        return null;
    }

    /**
     * The charges of the attempts written down in the invoice (pending_refs, boleto_pending_since)
     * that Efí has and that can still be paid or were paid; the txids Efí could not tell about; and
     * the last error of those.
     *
     * @return array{0: array<int, array{rail: string, reference: string, status: string, data: array<string, mixed>, created_at: mixed}>, 1: array<int, string>, 2: ?\Throwable}
     */
    private static function pendingCharges(PlatformInvoice $invoice): array
    {
        $found = [];
        $unchecked = [];
        $error = null;
        foreach ((array) data_get($invoice->metadata, 'pending_refs', []) as $txid) {
            try {
                if ($charge = self::pendingPixCharge((string) $txid)) {
                    $found[] = $charge;
                }
            } catch (\Throwable $e) {
                $unchecked[] = (string) $txid;
                $error = $e;
            }
        }

        return [[...$found, ...self::pendingBoletos($invoice)], $unchecked, $error];
    }

    /**
     * The Pix charge of an attempt, when Efí has it and it can still be paid or was paid. A refusal
     * (4xx, no such charge) is null; when Efí does not answer, the error is thrown.
     *
     * @return array{rail: string, reference: string, status: string, data: array<string, mixed>, created_at: mixed}|null
     */
    private static function pendingPixCharge(string $txid): ?array
    {
        try {
            $charge = self::client()->dueCharge($txid);
        } catch (\Throwable $e) {
            if (EfiClient::refused($e)) {
                return null;
            }
            throw $e;
        }
        $status = (string) ($charge['status'] ?? '');
        if (in_array($status, self::VOID_STATUSES, true) || (! self::isPaidStatus($status) && blank($charge['pixCopiaECola'] ?? null))) {
            return null;
        }

        return ['rail' => self::RAIL_PIX, 'reference' => $txid, 'status' => $status, 'data' => $charge, 'created_at' => data_get($charge, 'calendario.criacao')];
    }

    /**
     * Boletos of the invoice (custom_id = its number) created since the first attempt not yet
     * answered, that the invoice never had and that can still be paid or were paid. The listing of
     * Efí is in beta: when it fails, none is found.
     *
     * @return array<int, array{rail: string, reference: string, status: string, data: array<string, mixed>, created_at: mixed}>
     */
    private static function pendingBoletos(PlatformInvoice $invoice): array
    {
        $since = self::parseDate(data_get($invoice->metadata, 'boleto_pending_since'));
        if (is_null($since) || blank($invoice->number)) {
            return [];
        }
        $known = array_map('strval', (array) data_get($invoice->metadata, 'references', []));
        $found = [];
        foreach (self::client()->boletos((string) $invoice->number, $since) as $boleto) {
            $status = (string) ($boleto['status'] ?? '');
            if (in_array((string) $boleto['charge_id'], $known, true) || in_array($status, self::VOID_STATUSES, true)) {
                continue;
            }
            $found[] = ['rail' => self::RAIL_BOLETO, 'reference' => (string) $boleto['charge_id'], 'status' => $status, 'data' => $boleto, 'created_at' => $boleto['created_at'] ?? null];
        }
        usort($found, fn (array $a, array $b) => (int) $a['reference'] <=> (int) $b['reference']);

        return $found;
    }

    /**
     * Of the charges found for attempts whose answer was lost, the one paid (or else the newest)
     * becomes the charge of the invoice and the other unpaid ones are cancelled at Efí. Another one
     * paid too is a double payment.
     *
     * @param  non-empty-array<int, array{rail: string, reference: string, status: string, data: array<string, mixed>, created_at: mixed}>  $found
     * @param  array<int, string>  $unchecked  txids Efí could not tell about: a notice of one still finds the invoice
     */
    private static function adoptRecovered(PlatformInvoice $invoice, array $found, array $unchecked = []): PlatformInvoice
    {
        $chosen = self::chooseCharge($found);
        $others = array_values(array_filter($found, fn (array $charge) => $charge['reference'] !== $chosen['reference']));
        foreach ($others as $charge) {
            if (! self::isPaidStatus($charge['status'])) {
                self::cancelChargeAtBank($charge['rail'], $charge['reference']);
            }
        }
        $data = $chosen['data'];
        if ($chosen['rail'] === self::RAIL_BOLETO) {
            // The listing has only part of the boleto: the barcode and the Pix code come with it.
            try {
                $data = [...$data, ...self::client()->charge($chosen['reference'])];
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $invoice = self::adopt($invoice, $chosen['rail'], $chosen['reference'], $data, recovered: true, findable: [...$unchecked, ...array_column($others, 'reference')]);
        foreach ($others as $charge) {
            if (self::isPaidStatus($charge['status'])) {
                $invoice = self::syncReference($invoice->fresh(), $charge['reference']);
            }
        }

        return $invoice->fresh();
    }

    /**
     * The paid charge, or else the newest one.
     *
     * @param  non-empty-array<int, array{rail: string, reference: string, status: string, data: array<string, mixed>, created_at: mixed}>  $charges
     * @return array{rail: string, reference: string, status: string, data: array<string, mixed>, created_at: mixed}
     */
    private static function chooseCharge(array $charges): array
    {
        foreach ($charges as $charge) {
            if (self::isPaidStatus($charge['status'])) {
                return $charge;
            }
        }
        $newest = $charges[array_key_first($charges)];
        foreach ($charges as $charge) {
            // Later in the list is newer: the txids in the order of the attempts, the boletos by id.
            if ((self::parseDate($charge['created_at'])?->getTimestamp() ?? 0) >= (self::parseDate($newest['created_at'])?->getTimestamp() ?? 0)) {
                $newest = $charge;
            }
        }

        return $newest;
    }

    private static function isPaidStatus(string $status): bool
    {
        return in_array($status, self::PAID_STATUSES, true);
    }

    /**
     * A txid of a Pix charge has letters (ours start with the invoice number); the id of a boleto
     * has only digits.
     */
    private static function railOf(string $reference): string
    {
        return ctype_digit($reference) ? self::RAIL_BOLETO : self::RAIL_PIX;
    }

    private static function cancelChargeAtBank(string $rail, string $reference): void
    {
        try {
            $rail === self::RAIL_PIX ? self::client()->cancelDueCharge($reference) : self::client()->cancelCharge($reference);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function isPix(PlatformInvoice $invoice): bool
    {
        return data_get($invoice->metadata, 'rail') === self::RAIL_PIX;
    }

    public static function isBoleto(PlatformInvoice $invoice): bool
    {
        return filled($invoice->provider_reference) && ! self::isPix($invoice) && ! self::isManualInvoice($invoice);
    }

    /**
     * Cancels the charge of an invoice at the bank (the invoice itself is left as it is).
     */
    private static function cancelAtBank(PlatformInvoice $invoice): void
    {
        if (blank($invoice->provider_reference) || in_array($invoice->provider_status, self::VOID_STATUSES, true)) {
            return;
        }
        self::cancelChargeAtBank(self::isPix($invoice) ? self::RAIL_PIX : self::RAIL_BOLETO, (string) $invoice->provider_reference);
    }

    /**
     * Invoice of the manual provider: open at once, with the payment instructions of the operator.
     */
    private static function issueManually(PlatformInvoice $invoice): PlatformInvoice
    {
        $metadata = array_merge((array) $invoice->metadata, ['manual' => true]);
        unset($metadata['issue_error'], $metadata['issue_attempts']);
        $invoice->forceFill([
            'provider' => self::PROVIDER,
            'provider_reference' => null,
            'provider_status' => 'MANUAL',
            'status' => PlatformInvoice::STATUS_OPEN,
            'payment_details' => ['instructions' => (string) config('platform.billing.manual_instructions')],
            'metadata' => $metadata,
            'synced_at' => now(),
        ])->save();
        audit_log('platform.invoice.issued', $invoice, ['manual' => true], $invoice->team_id, 'system');
        self::notifyIssued($invoice);

        return $invoice;
    }

    public static function isManualInvoice(PlatformInvoice $invoice): bool
    {
        return (bool) data_get($invoice->metadata, 'manual', false) && blank($invoice->provider_reference);
    }

    /**
     * Reads the charge from Efí and applies its status to the invoice.
     */
    public static function sync(PlatformInvoice $invoice, ?int $amountPaidCents = null): PlatformInvoice
    {
        if (blank($invoice->provider_reference)) {
            return $invoice;
        }
        if (self::isPix($invoice)) {
            return self::syncPix($invoice);
        }
        $data = self::client()->charge($invoice->provider_reference);
        $status = (string) data_get($data, 'status', '');
        $details = self::boletoDetails($data);
        $hadDetails = self::hasPaymentData($invoice);
        $invoice->forceFill([
            'provider_status' => $status !== '' ? $status : $invoice->provider_status,
            'payment_details' => array_merge((array) $invoice->payment_details, $details),
            'synced_at' => now(),
        ])->save();

        if (in_array($status, self::PAID_STATUSES, true)) {
            // The amount received (with fine and interest) comes with the notification.
            self::markPaid($invoice, $amountPaidCents ?? $invoice->amount_cents, $status === 'settled' ? 'MANUAL' : 'BOLETO');
        } elseif (in_array($status, self::VOID_STATUSES, true) && $invoice->status === PlatformInvoice::STATUS_OPEN) {
            $invoice->forceFill([
                'status' => PlatformInvoice::STATUS_VOID,
                'metadata' => array_merge((array) $invoice->metadata, ['void_reason' => $status]),
            ])->save();
            audit_log('platform.invoice.void', $invoice, ['status' => $status], $invoice->team_id, 'system');
        } elseif (! $hadDetails && $details !== [] && $invoice->status === PlatformInvoice::STATUS_OPEN) {
            self::notifyIssued($invoice->fresh());
        }
        if (in_array($status, self::OVERDUE_STATUSES, true)) {
            self::flagOverdue($invoice->fresh());
        }

        return $invoice->fresh();
    }

    private static function syncPix(PlatformInvoice $invoice): PlatformInvoice
    {
        $charge = self::client()->dueCharge($invoice->provider_reference);
        $status = (string) ($charge['status'] ?? '');
        $invoice->forceFill([
            'provider_status' => $status !== '' ? $status : $invoice->provider_status,
            'payment_details' => array_merge((array) $invoice->payment_details, array_filter([
                'txid' => $invoice->provider_reference,
                'pix_copia_e_cola' => $charge['pixCopiaECola'] ?? null,
            ], fn ($value) => filled($value))),
            'synced_at' => now(),
        ])->save();

        if (in_array($status, self::PAID_STATUSES, true)) {
            $payments = array_values(array_filter((array) ($charge['pix'] ?? []), 'is_array'));
            $received = array_sum(array_map(fn (array $pix) => (int) self::toCents($pix['valor'] ?? null), $payments));
            self::markPaid($invoice, $received > 0 ? $received : $invoice->amount_cents, 'PIX', self::parseDate($payments[0]['horario'] ?? null));
        } elseif (in_array($status, self::VOID_STATUSES, true) && $invoice->status === PlatformInvoice::STATUS_OPEN) {
            $invoice->forceFill([
                'status' => PlatformInvoice::STATUS_VOID,
                'metadata' => array_merge((array) $invoice->metadata, ['void_reason' => $status]),
            ])->save();
            audit_log('platform.invoice.void', $invoice, ['status' => $status], $invoice->team_id, 'system');
        }

        return $invoice->fresh();
    }

    /**
     * Efí named a charge of the invoice that is not its current one: one of an attempt whose
     * answer was lost, a duplicate, or the one it had before a new charge. Read back from Efí:
     * - paid, invoice not paid: the current charge is cancelled, this one becomes the charge of
     *   the invoice and settles it;
     * - paid, invoice already paid: paid twice, the operator refunds one of the payments;
     * - not paid, and the invoice has another charge (or is no longer open): this one is cancelled;
     * - not paid, invoice open without a charge: this one becomes its charge.
     */
    public static function syncReference(PlatformInvoice $invoice, string $reference, ?int $amountPaidCents = null): PlatformInvoice
    {
        if ($reference === '' || $reference === (string) $invoice->provider_reference) {
            return self::sync($invoice, $amountPaidCents);
        }
        $rail = self::railOf($reference);
        $data = $rail === self::RAIL_PIX ? self::client()->dueCharge($reference) : self::client()->charge($reference);
        if ($rail === self::RAIL_BOLETO && filled(data_get($data, 'custom_id')) && (string) data_get($data, 'custom_id') !== (string) $invoice->number) {
            Log::warning('An Efí boleto of another invoice was ignored.', ['invoice' => $invoice->number, 'charge_id' => $reference]);

            return $invoice;
        }
        $status = (string) ($data['status'] ?? '');
        if (in_array($status, self::VOID_STATUSES, true)) {
            return $invoice;
        }
        if (self::isPaidStatus($status)) {
            if ($invoice->status === PlatformInvoice::STATUS_PAID) {
                self::recordDoublePayment($invoice, $reference, self::receivedCents($rail, $data, $amountPaidCents) ?? $invoice->amount_cents);

                return $invoice->fresh();
            }
            self::cancelAtBank($invoice);

            return self::adopt($invoice, $rail, $reference, $data, recovered: true, findable: array_filter([(string) $invoice->provider_reference]), amountPaidCents: $amountPaidCents);
        }
        if (filled($invoice->provider_reference) || $invoice->status !== PlatformInvoice::STATUS_OPEN) {
            self::cancelChargeAtBank($rail, $reference);

            return $invoice;
        }

        return self::adopt($invoice, $rail, $reference, $data, recovered: true);
    }

    /**
     * Amount received for a charge: the Pix payments it lists, or what the boleto notification brought.
     *
     * @param  array<string, mixed>  $data
     */
    private static function receivedCents(string $rail, array $data, ?int $amountPaidCents): ?int
    {
        if ($rail === self::RAIL_BOLETO) {
            return $amountPaidCents ?? (is_numeric($data['total'] ?? null) ? (int) $data['total'] : null);
        }
        $received = array_sum(array_map(fn (array $pix) => (int) self::toCents($pix['valor'] ?? null), array_values(array_filter((array) ($data['pix'] ?? []), 'is_array'))));

        return $received > 0 ? $received : null;
    }

    private static function recordDoublePayment(PlatformInvoice $invoice, string $reference, int $amountCents): void
    {
        $metadata = (array) $invoice->metadata;
        $doubles = array_values(array_filter((array) ($metadata['double_payments'] ?? []), 'is_array'));
        if (in_array($reference, array_map(fn (array $double) => (string) ($double['reference'] ?? ''), $doubles), true)) {
            return;
        }
        $doubles[] = ['reference' => $reference, 'amount_cents' => $amountCents, 'detected_at' => now()->toIso8601String()];
        $metadata['double_payments'] = $doubles;
        $metadata['references'] = array_values(array_unique(array_map('strval', [...(array) ($metadata['references'] ?? []), $reference])));
        $invoice->forceFill(['metadata' => $metadata])->save();
        report(new \RuntimeException("Invoice {$invoice->number} was paid twice: the Efí charge {$reference} was paid after the invoice was settled. Refund one of the payments through Efí."));
        audit_log('platform.invoice.double_payment', $invoice, ['reference' => $reference, 'amount_cents' => $amountCents], $invoice->team_id, 'system');
    }

    public static function hasPaymentData(PlatformInvoice $invoice): bool
    {
        return filled(data_get($invoice->payment_details, 'pix_copia_e_cola')) || filled(data_get($invoice->payment_details, 'linha_digitavel'));
    }

    public static function markPaid(PlatformInvoice $invoice, ?int $amountPaidCents = null, ?string $method = null, ?CarbonInterface $paidAt = null, string $actorType = 'system'): void
    {
        $paid = DB::transaction(function () use ($invoice, $amountPaidCents, $method, $paidAt) {
            $locked = PlatformInvoice::query()->lockForUpdate()->find($invoice->id);
            if (! $locked || $locked->status === PlatformInvoice::STATUS_PAID) {
                return null;
            }
            $locked->forceFill([
                'status' => PlatformInvoice::STATUS_PAID,
                'paid_at' => $paidAt ?? now(),
                'amount_paid_cents' => $amountPaidCents ?? $locked->amount_cents,
                'payment_method' => $method,
            ])->save();

            return $locked;
        });
        if (! $paid) {
            return;
        }

        $tenant = PlatformTenant::forTeam($paid->team_id);
        $wasPending = $tenant->status === PlatformTenant::STATUS_PENDING || ! $tenant->hasPlan();
        $wasStopped = in_array($tenant->status, [PlatformTenant::STATUS_CANCELLED, PlatformTenant::STATUS_SUSPENDED, PlatformTenant::STATUS_HARD_SUSPENDED], true)
            && in_array($tenant->suspension_reason, [TenantLifecycle::REASON_OVERDUE, TenantLifecycle::REASON_CANCELLED, null], true);

        if ($paid->type === PlatformInvoice::TYPE_SUBSCRIPTION) {
            $updates = [
                'plan' => $paid->plan,
                'billing_interval' => $paid->billing_interval,
                'current_period_start' => $paid->period_start,
                'current_period_end' => $paid->period_end,
                'billing_provider' => self::PROVIDER,
                'pending_plan' => null,
                'pending_interval' => null,
                'cancel_at_period_end' => false,
            ];
            if (! self::hasOverdueInvoices($tenant->team_id)) {
                $updates['past_due_since'] = null;
            }
            $tenant->update($updates);
        } elseif ($paid->type === PlatformInvoice::TYPE_UPGRADE && PlanCatalog::exists($paid->plan)) {
            $tenant->update(['plan' => $paid->plan]);
        }
        $tenant = $tenant->fresh();

        if ($wasPending) {
            $tenant->update(['status' => PlatformTenant::STATUS_ACTIVE, 'suspension_reason' => null, 'suspended_at' => null]);
            if (is_null($tenant->provisioned_at)) {
                ProvisionTenant::dispatch($tenant->team_id);
            }
        } elseif ($wasStopped && is_null($tenant->past_due_since)) {
            TenantLifecycle::reactivate($tenant);
        }
        $tenant = $tenant->fresh();
        self::syncCoolifySubscription($tenant);
        audit_log('platform.invoice.paid', $paid, [
            'amount_paid_cents' => $paid->amount_paid_cents,
            'method' => $method,
            'type' => $paid->type,
        ], $paid->team_id, $actorType);
        TenantLifecycle::notify($tenant, __('Payment confirmed'), array_values(array_filter([
            __('We received the payment of invoice :number (:amount). Thank you!', ['number' => $paid->number, 'amount' => formatPlatformMoney((int) $paid->amount_paid_cents, 'brl')]),
            $wasPending ? __('Thank you! Your plan is being activated; this can take a few seconds.') : null,
        ])), PlatformNotification::KIND_BILLING);
    }

    /**
     * Coolify (cloud mode) opens the dashboard only for teams with a paid subscription record.
     */
    public static function syncCoolifySubscription(PlatformTenant $tenant): void
    {
        Subscription::query()->updateOrCreate(['team_id' => $tenant->team_id], [
            'stripe_invoice_paid' => self::hasActivePlan($tenant),
            'stripe_cancel_at_period_end' => (bool) $tenant->cancel_at_period_end,
        ]);
    }

    public static function hasOverdueInvoices(int $teamId): bool
    {
        return PlatformInvoice::query()
            ->where('team_id', $teamId)
            ->where('provider', self::PROVIDER)
            ->where('type', PlatformInvoice::TYPE_SUBSCRIPTION)
            ->where('status', PlatformInvoice::STATUS_OPEN)
            ->whereDate('due_date', '<', today())
            ->exists();
    }

    /**
     * Overdue renewal: the tenant becomes past due (suspension after 7 days, stop after 30 days).
     */
    public static function flagOverdue(PlatformInvoice $invoice): void
    {
        if ($invoice->status !== PlatformInvoice::STATUS_OPEN || $invoice->type !== PlatformInvoice::TYPE_SUBSCRIPTION || ! $invoice->due_date?->isPast()) {
            return;
        }
        $tenant = PlatformTenant::forTeam($invoice->team_id);
        if (! self::hasActivePlan($tenant) || $tenant->past_due_since) {
            return;
        }
        $tenant->update(['past_due_since' => $invoice->due_date->copy()->endOfDay()]);
        audit_log('platform.invoice.overdue', $invoice, ['due_date' => $invoice->due_date->toDateString()], $invoice->team_id, 'system');
        TenantLifecycle::notify($tenant, __('Payment failed'), [
            __('Invoice :number is overdue. Pay it with Pix or boleto to avoid interruptions.', ['number' => $invoice->number]),
            __('Deployments are suspended after :days days and containers are stopped after :hard days.', [
                'days' => (int) config('platform.enforcement.suspend_after_days', 7),
                'hard' => (int) config('platform.enforcement.hard_suspend_after_days', 30),
            ]),
        ], PlatformNotification::KIND_BILLING);
    }

    /**
     * Scheduler entry point (every 15 minutes).
     */
    public static function runCycle(): void
    {
        if (! self::ready()) {
            return;
        }
        self::renewDue();
        self::markOverdue();
        self::reconcileOpen();
    }

    public static function renewDue(): int
    {
        $count = 0;
        PlatformTenant::query()
            ->where('billing_provider', self::PROVIDER)
            ->whereNotNull('plan')
            ->whereNotIn('status', [PlatformTenant::STATUS_PENDING, PlatformTenant::STATUS_CANCELLED])
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '<=', now())
            ->chunkById(100, function ($tenants) use (&$count) {
                foreach ($tenants as $tenant) {
                    try {
                        if (self::renew($tenant)) {
                            $count++;
                        }
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            });

        return $count;
    }

    public static function renew(PlatformTenant $tenant): ?PlatformInvoice
    {
        if ($tenant->cancel_at_period_end) {
            self::endSubscription($tenant);

            return null;
        }
        if ($tenant->billing_exempt) {
            self::renewWithoutCharge($tenant);

            return null;
        }
        $start = CarbonImmutable::instance($tenant->current_period_end);
        $existing = PlatformInvoice::query()
            ->where('team_id', $tenant->team_id)
            ->where('type', PlatformInvoice::TYPE_SUBSCRIPTION)
            ->where('period_start', $start)
            ->first();
        if ($existing) {
            return null;
        }
        $plan = PlanCatalog::exists($tenant->pending_plan) ? $tenant->pending_plan : $tenant->plan;
        $interval = $tenant->pending_interval ?: ($tenant->billing_interval ?: PlanCatalog::INTERVAL_MONTHLY);
        $price = self::priceCents($plan, $interval);
        if (is_null($price)) {
            [$plan, $interval] = [$tenant->plan, $tenant->billing_interval ?: PlanCatalog::INTERVAL_MONTHLY];
            $price = self::priceCents($plan, $interval);
        }
        if (is_null($price)) {
            audit_log('platform.invoice.renewal_skipped', $tenant, ['reason' => 'plan without price', 'plan' => $plan], $tenant->team_id, 'system');

            return null;
        }
        $usageFrom = $tenant->current_period_start
            ?? ($interval === PlanCatalog::INTERVAL_YEARLY ? $start->subYearNoOverflow() : $start->subMonthNoOverflow());
        $usage = PricingEngine::calculate($tenant, $usageFrom, $start);
        $lines = [self::planLine($plan, $interval, $price)];
        foreach ((array) ($usage['lines'] ?? []) as $line) {
            if ((int) ($line['amount_cents'] ?? 0) > 0) {
                $lines[] = $line;
            }
        }
        $invoice = self::createInvoice($tenant, PlatformInvoice::TYPE_SUBSCRIPTION, $plan, $interval, $start, self::periodEnd($start, $interval), $lines);
        $invoice->forceFill(['metadata' => array_merge((array) $invoice->metadata, [
            'usage_from' => CarbonImmutable::instance($usageFrom)->toIso8601String(),
            'usage_to' => $start->toIso8601String(),
        ])])->save();
        try {
            self::issue($invoice);
        } catch (\Throwable $e) {
            report($e);
        }

        return $invoice;
    }

    /**
     * Courtesy accounts (see the operator console): the period moves on without an invoice.
     */
    public static function renewWithoutCharge(PlatformTenant $tenant): void
    {
        $interval = $tenant->billing_interval ?: PlanCatalog::INTERVAL_MONTHLY;
        $start = CarbonImmutable::instance($tenant->current_period_end ?? now());
        $plan = PlanCatalog::exists($tenant->pending_plan) ? $tenant->pending_plan : $tenant->plan;
        $tenant->update([
            'plan' => $plan,
            'current_period_start' => $start,
            'current_period_end' => self::periodEnd($start, $interval),
            'pending_plan' => null,
            'pending_interval' => null,
        ]);
        audit_log('platform.subscription.renewed_without_charge', $tenant, ['plan' => $plan], $tenant->team_id, 'system');
    }

    public static function endSubscription(PlatformTenant $tenant): void
    {
        $tenant->update([
            'status' => PlatformTenant::STATUS_CANCELLED,
            'suspended_at' => now(),
            'suspension_reason' => TenantLifecycle::REASON_CANCELLED,
            'cancel_at_period_end' => false,
            'pending_plan' => null,
            'pending_interval' => null,
        ]);
        $tenant = $tenant->fresh();
        self::syncCoolifySubscription($tenant);
        audit_log('platform.subscription.ended', $tenant, [], $tenant->team_id, 'system');
        TenantLifecycle::notify($tenant, __('Subscription cancelled'), [
            __('Your subscription ended. Deployments are disabled and the containers will be stopped in :days days unless you subscribe again.', [
                'days' => (int) config('platform.enforcement.suspend_after_days', 7),
            ]),
        ], PlatformNotification::KIND_BILLING);
    }

    public static function markOverdue(): int
    {
        $count = 0;
        PlatformInvoice::query()
            ->where('provider', self::PROVIDER)
            ->where('status', PlatformInvoice::STATUS_OPEN)
            ->whereDate('due_date', '<', today())
            ->chunkById(200, function ($invoices) use (&$count) {
                foreach ($invoices as $invoice) {
                    if ($invoice->type === PlatformInvoice::TYPE_UPGRADE) {
                        self::cancelInvoice($invoice, 'system');

                        continue;
                    }
                    self::flagOverdue($invoice);
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Missed webhooks and charges that failed to register are picked up here.
     */
    public static function reconcileOpen(): int
    {
        $count = 0;
        PlatformInvoice::query()
            ->where('provider', self::PROVIDER)
            ->where('status', PlatformInvoice::STATUS_OPEN)
            ->where(fn ($query) => $query->whereNull('synced_at')->orWhere('synced_at', '<', now()->subMinutes(30)))
            ->orderBy('id')
            ->limit(300)
            ->get()
            ->each(function (PlatformInvoice $invoice) use (&$count) {
                if (self::isManualInvoice($invoice)) {
                    return;
                }
                if (blank($invoice->provider_reference)) {
                    if ((int) data_get($invoice->metadata, 'issue_attempts', 0) < self::MAX_ISSUE_ATTEMPTS) {
                        try {
                            self::issue($invoice);
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }

                    return;
                }
                PlatformSyncInvoiceJob::dispatch($invoice->id);
                $count++;
            });

        return $count;
    }

    /**
     * Pix notifications of the key (standard of the Banco Central): {"pix": [{"txid": ...}]}. Only
     * the txid is used; the charge is read again from the Pix API.
     *
     * @param  array<mixed>  $payload
     */
    public static function handleWebhook(array $payload): int
    {
        $count = 0;
        foreach ((array) ($payload['pix'] ?? []) as $pix) {
            $txid = (string) data_get($pix, 'txid', '');
            $invoice = $txid === '' ? null : self::invoiceOfReference($txid);
            if ($invoice) {
                self::dispatchSync($invoice, $txid);
                $count++;
            }
        }
        PlatformSetting::put('efi.last_webhook_at', now()->toIso8601String());

        return $count;
    }

    /**
     * The invoice of a charge: the one whose current charge it is, or one an attempt whose answer
     * was lost may have created it for (pending_refs), or one that had it before (references).
     */
    public static function invoiceOfReference(string $reference): ?PlatformInvoice
    {
        return PlatformInvoice::query()->where('provider', self::PROVIDER)->where('provider_reference', $reference)->first()
            ?? PlatformInvoice::query()
                ->where('provider', self::PROVIDER)
                ->where(fn ($query) => $query
                    ->whereRaw("jsonb_exists_any(metadata::jsonb -> 'pending_refs', array[cast(? as text)])", [$reference])
                    ->orWhereRaw("jsonb_exists_any(metadata::jsonb -> 'references', array[cast(? as text)])", [$reference]))
                ->latest('id')
                ->first();
    }

    /**
     * A charge that is not the current one of its invoice is checked by syncReference.
     */
    private static function dispatchSync(PlatformInvoice $invoice, string $reference, ?int $amountPaidCents = null): void
    {
        PlatformSyncInvoiceJob::dispatch($invoice->id, 0, $amountPaidCents, $reference === (string) $invoice->provider_reference ? null : $reference);
    }

    /**
     * Notification of the boletos: Efí posts only a token; the changes it stands for are read
     * from the Cobranças API, and each charge again before its invoice changes.
     */
    public static function handleChargeNotification(string $token): int
    {
        $count = 0;
        $charges = [];
        $customIds = [];
        foreach (self::client()->notification($token) as $change) {
            $chargeId = (string) data_get($change, 'identifiers.charge_id', '');
            if ($chargeId !== '') {
                $charges[$chargeId] = data_get($change, 'status.current') === 'paid' && is_numeric(data_get($change, 'value')) ? (int) data_get($change, 'value') : ($charges[$chargeId] ?? null);
                $customIds[$chargeId] = filled(data_get($change, 'custom_id')) ? (string) data_get($change, 'custom_id') : ($customIds[$chargeId] ?? null);
            }
        }
        foreach ($charges as $chargeId => $value) {
            $chargeId = (string) $chargeId;
            $invoice = self::invoiceOfReference($chargeId) ?? self::invoiceOfCustomId($customIds[$chargeId] ?? null, $chargeId);
            if ($invoice) {
                self::dispatchSync($invoice, $chargeId, $value);
                $count++;
            }
        }
        PlatformSetting::put('efi.last_webhook_at', now()->toIso8601String());

        return $count;
    }

    /**
     * A boleto no invoice knows (its answer was lost): its custom_id is the number of its
     * invoice, read from the boleto when the notification does not bring it.
     */
    private static function invoiceOfCustomId(?string $customId, string $chargeId): ?PlatformInvoice
    {
        if (blank($customId)) {
            try {
                $customId = (string) data_get(self::client()->charge($chargeId), 'custom_id', '');
            } catch (\Throwable $e) {
                report($e);

                return null;
            }
        }

        return $customId === '' ? null : PlatformInvoice::query()->where('provider', self::PROVIDER)->where('number', $customId)->first();
    }

    /**
     * New charge for an unpaid invoice (expired boleto, changed payer details...).
     */
    public static function reissue(PlatformInvoice $invoice): PlatformInvoice
    {
        if ($invoice->status === PlatformInvoice::STATUS_PAID) {
            return $invoice;
        }
        self::cancelAtBank($invoice);
        if (self::settlePendingAttempts($invoice)) {
            return $invoice->fresh();
        }
        $invoice = $invoice->fresh();
        $metadata = (array) $invoice->metadata;
        unset($metadata['void_reason'], $metadata['issue_attempts'], $metadata['issue_error'], $metadata['notified_at'], $metadata['rail'], $metadata['pending_refs'], $metadata['boleto_pending_since']);
        $invoice->forceFill([
            'status' => PlatformInvoice::STATUS_OPEN,
            'provider_reference' => null,
            'provider_status' => null,
            'payment_details' => null,
            'due_date' => now()->addDays(max(1, (int) config('platform.billing.due_days', 5)))->toDateString(),
            'metadata' => $metadata,
        ])->save();

        return self::issue($invoice->fresh());
    }

    /**
     * Before a new charge: the charges of attempts whose answer was lost. One already paid settles
     * the invoice (true: no other charge is issued); the others are cancelled at Efí. Those Efí
     * could not tell about stay in references, so a payment notice still finds the invoice.
     */
    private static function settlePendingAttempts(PlatformInvoice $invoice): bool
    {
        [$found, $unchecked, $error] = self::pendingCharges($invoice);
        if ($error) {
            report($error);
        }
        foreach ($found as $charge) {
            if (self::isPaidStatus($charge['status'])) {
                return self::adoptRecovered($invoice, $found, $unchecked)->status === PlatformInvoice::STATUS_PAID;
            }
        }
        foreach ($found as $charge) {
            self::cancelChargeAtBank($charge['rail'], $charge['reference']);
        }
        $keep = [...$unchecked, ...array_column($found, 'reference')];
        if ($keep !== []) {
            $metadata = (array) $invoice->metadata;
            $metadata['references'] = array_values(array_unique(array_map('strval', [...(array) ($metadata['references'] ?? []), ...$keep])));
            $invoice->forceFill(['metadata' => $metadata])->save();
        }

        return false;
    }

    public static function cancelInvoice(PlatformInvoice $invoice, string $actorType = 'user'): void
    {
        if ($invoice->status !== PlatformInvoice::STATUS_OPEN) {
            return;
        }
        self::cancelAtBank($invoice);
        // A charge of an attempt whose answer was lost may have been paid (Efí also sends the
        // boleto to the payer): that invoice is settled, never cancelled. The others are
        // cancelled at Efí, so they can not be paid after the invoice.
        if (self::settlePendingAttempts($invoice)) {
            $invoice->refresh();

            return;
        }
        $invoice->forceFill([
            'status' => PlatformInvoice::STATUS_VOID,
            'metadata' => array_merge(Arr::except((array) $invoice->metadata, ['pending_refs', 'boleto_pending_since']), ['void_reason' => 'superseded']),
        ])->save();
        audit_log('platform.invoice.cancelled', $invoice, [], $invoice->team_id, $actorType);
    }

    private static function voidOpenInvoices(PlatformTenant $tenant, string $type): void
    {
        PlatformInvoice::query()
            ->where('team_id', $tenant->team_id)
            ->where('provider', self::PROVIDER)
            ->where('type', $type)
            ->where('status', PlatformInvoice::STATUS_OPEN)
            ->get()
            ->each(fn (PlatformInvoice $invoice) => self::cancelInvoice($invoice, 'system'));
    }

    /**
     * Tests the Efí environment in use (EfiConnectionCheck) and registers the Pix webhook of the
     * key when the dashboard can be reached. Boletos need no registration: each one carries its
     * notification address. "registered" lists the methods that can charge; "errors" what failed,
     * with how to fix it (the webhook only when Efí refused it).
     *
     * @return array{url: string, registered: array<int, string>, errors: array<string, string>, check: array<string, mixed>}
     */
    public static function registerWebhooks(): array
    {
        $check = EfiConnectionCheck::run();
        $registered = [];
        $errors = [];
        foreach ([BillingProfile::PIX => 'pix', BillingProfile::BOLETO => 'boleto', 'webhook' => 'webhook'] as $method => $key) {
            $item = $check[$key];
            if ($item['status'] === EfiConnectionCheck::OK && $key !== 'webhook') {
                $registered[] = $method;
            } elseif (in_array($item['status'], [EfiConnectionCheck::FAILED, EfiConnectionCheck::WARNING], true)) {
                $errors[$method] = trim($item['title'].' '.($item['fix'] ?? ''));
            }
        }

        return ['url' => EfiSettings::webhookUrl(), 'registered' => $registered, 'errors' => $errors, 'check' => $check];
    }

    /**
     * Sandbox only: a boleto is settled through the API; Pix charges have no payment endpoint
     * there, so their confirmation is recorded directly.
     */
    public static function simulatePayment(PlatformInvoice $invoice, string $actorType = 'user'): void
    {
        if (! EfiSettings::isSandbox() || blank($invoice->provider_reference)) {
            throw new \RuntimeException(__('Payments can only be simulated with the manual provider or the Efí sandbox.'));
        }
        if (self::isPix($invoice)) {
            self::markPaid($invoice, $invoice->amount_cents, 'SIMULATED', now(), $actorType);

            return;
        }
        self::client()->settleCharge((string) $invoice->provider_reference);
        self::sync($invoice);
    }

    public static function describe(PlatformInvoice $invoice): string
    {
        $plan = PlanCatalog::get($invoice->plan)['name'] ?? (string) $invoice->plan;

        return match ($invoice->type) {
            PlatformInvoice::TYPE_UPGRADE => __('Upgrade to :plan', ['plan' => $plan]),
            default => __('Plan :plan', ['plan' => $plan]).' ('.($invoice->billing_interval === PlanCatalog::INTERVAL_YEARLY ? __('yearly') : __('monthly')).')',
        };
    }

    public static function notifyIssued(PlatformInvoice $invoice): void
    {
        $metadata = (array) $invoice->metadata;
        if (filled($metadata['notified_at'] ?? null)) {
            return;
        }
        $invoice->forceFill(['metadata' => array_merge($metadata, ['notified_at' => now()->toIso8601String()])])->save();
        $tenant = PlatformTenant::forTeam($invoice->team_id);
        $lines = [
            __('Invoice :number of :amount is available, due on :date.', [
                'number' => $invoice->number,
                'amount' => $invoice->formattedAmount(),
                'date' => $invoice->due_date?->format('d/m/Y'),
            ]),
            self::describe($invoice),
        ];
        if ($pix = data_get($invoice->payment_details, 'pix_copia_e_cola')) {
            $lines[] = __('Pix (copy and paste):').' '.$pix;
        }
        if ($line = data_get($invoice->payment_details, 'linha_digitavel')) {
            $lines[] = __('Boleto:').' '.$line;
        }
        if ($instructions = data_get($invoice->payment_details, 'instructions')) {
            $lines[] = (string) $instructions;
        }
        TenantLifecycle::notify($tenant, __('Invoice available'), $lines, PlatformNotification::KIND_BILLING);
    }

    private static function parseDate(mixed $value): ?CarbonImmutable
    {
        if (blank($value)) {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }
}
