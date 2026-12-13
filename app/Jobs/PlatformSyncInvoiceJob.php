<?php

namespace App\Jobs;

use App\Models\PlatformInvoice;
use App\Services\Platform\Efi\EfiSettings;
use App\Services\Platform\PlatformBilling;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Reads an invoice's charge from Efí. While Efí is still generating the payment data the job
 * checks again every 10 seconds (up to 2 minutes). A notice of another charge of the invoice (an
 * attempt whose answer was lost, a duplicate, the charge of before) is checked by syncReference,
 * also when the invoice is already paid, to tell a double payment.
 */
class PlatformSyncInvoiceJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $uniqueFor = 30;

    /**
     * @param  int|null  $amountPaidCents  amount received, when a notification brought it
     * @param  string|null  $reference  charge named by a notice when it is not the current one of the invoice
     */
    public function __construct(public int $invoiceId, public int $attempt = 0, public ?int $amountPaidCents = null, public ?string $reference = null)
    {
        $this->onQueue('high');
    }

    public function uniqueId(): string
    {
        return $this->invoiceId.(filled($this->reference) ? ':'.$this->reference : '');
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(): void
    {
        $invoice = PlatformInvoice::query()->find($this->invoiceId);
        if (! $invoice || $invoice->provider !== PlatformBilling::PROVIDER || ! EfiSettings::isConfigured()) {
            return;
        }
        if (filled($this->reference) && $this->reference !== (string) $invoice->provider_reference) {
            PlatformBilling::syncReference($invoice, (string) $this->reference, $this->amountPaidCents);

            return;
        }
        $invoice = PlatformBilling::sync($invoice, $this->amountPaidCents);
        if ($invoice->status === PlatformInvoice::STATUS_OPEN && ! PlatformBilling::hasPaymentData($invoice) && $this->attempt < 12) {
            self::dispatch($invoice->id, $this->attempt + 1)->delay(now()->addSeconds(10));
        }
    }
}
