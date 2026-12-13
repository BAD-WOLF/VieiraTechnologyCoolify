<?php

/*
 * A charge Efí created while its answer was lost is found and used, never created twice, and a
 * notice of a charge that is not the current one of its invoice never loses the payment.
 */

use App\Jobs\PlatformSyncInvoiceJob;
use App\Livewire\Platform\AdminBilling;
use App\Livewire\Platform\AdminPlans;
use App\Models\AuditLog;
use App\Models\PlatformInvoice;
use App\Models\PlatformTenant;
use App\Services\Platform\Efi\EfiClient;
use App\Services\Platform\Efi\EfiException;
use App\Services\Platform\PlatformBilling;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Livewire\Livewire;

require_once __DIR__.'/Support/efi.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    efiSetUp();
    Http::preventStrayRequests();
    Sleep::fake();
    $GLOBALS['recoveryNumber'] = null;
});

afterEach(fn () => efiTearDown());

const RECOVERY_TIMEOUT = 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received';

/**
 * Open invoice not issued yet, with what earlier attempts left in its metadata.
 *
 * @param  array<string, mixed>  $metadata
 */
function recoveryInvoice(PlatformTenant $tenant, array $metadata = []): PlatformInvoice
{
    $invoice = PlatformBilling::createInvoice($tenant, PlatformInvoice::TYPE_SUBSCRIPTION, 'pro', 'monthly', now(), now()->addMonth(), [PlatformBilling::planLine('pro', 'monthly', 14990)]);
    $invoice->forceFill(['metadata' => [...(array) $invoice->metadata, ...$metadata]])->save();

    return $invoice->fresh();
}

/** A txid like the ones of the invoice: its number, then letters, 32 in all. */
function recoveryTxid(PlatformInvoice $invoice): string
{
    $prefix = (string) preg_replace('/[^A-Za-z0-9]/', '', (string) $invoice->number);

    return $prefix.str_repeat('Q', 32 - strlen($prefix));
}

/** Requests sent with $method to a URL starting with $prefix. */
function recoverySent(string $method, string $prefix): int
{
    return Http::recorded(fn (Request $request) => $request->method() === $method && str_starts_with($request->url(), $prefix))->count();
}

function recoveryAudited(string $action): int
{
    return AuditLog::query()->where('action', $action)->count();
}

/**
 * @return array<string, mixed>
 */
function recoveryQuery(Request $request): array
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

    return $query;
}

/**
 * Pix charge with a due date as GET /v2/cobv/{txid} returns it.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function recoveryDueCharge(Request $request, array $changes = []): array
{
    return array_replace_recursive([
        'txid' => basename((string) parse_url($request->url(), PHP_URL_PATH)),
        'status' => 'ATIVA',
        'calendario' => ['criacao' => now()->toIso8601String()],
        'pixCopiaECola' => '00020101PIX-RECOVERED',
    ], $changes);
}

/**
 * A boleto as the listing GET /v1/charges returns it.
 *
 * @return array<string, mixed>
 */
function recoveryListed(int $chargeId, ?string $customId, string $status = 'waiting'): array
{
    return ['charge_id' => $chargeId, 'custom_id' => $customId, 'status' => $status, 'total' => 14990, 'created_at' => now()->toDateTimeString()];
}

/**
 * A boleto as GET /v1/charge/{id} returns it.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function recoveryBillet(int $chargeId, array $changes = []): array
{
    return array_replace_recursive([
        'charge_id' => $chargeId,
        'status' => 'waiting',
        'total' => 14990,
        'custom_id' => null,
        'payment' => ['method' => 'banking_billet', 'banking_billet' => [
            'barcode' => '36490.00019 00000.000001 00000.000000 1 9876000000'.$chargeId,
            'pix' => ['qrcode' => '00020101BOLIX'.$chargeId],
            'link' => "https://download.sejaefi.com.br/v1/link/{$chargeId}/",
            'pdf' => ['charge' => "https://download.sejaefi.com.br/v1/{$chargeId}.pdf"],
        ]],
    ], $changes);
}

it('keeps the Pix charge Efí created when the answer to the creation is lost', function () {
    Http::fake([
        EFI_PIX.'/v2/cobv/*' => fn (Request $request) => $request->method() === 'PUT'
            ? Http::failedConnection(RECOVERY_TIMEOUT)($request)
            : Http::response(recoveryDueCharge($request)),
    ]);
    efiFake();

    $invoice = PlatformBilling::subscribe(efiPixTenant(), 'pro', 'monthly')['invoice'];

    expect(PlatformBilling::isPix($invoice))->toBeTrue()
        ->and($invoice->status)->toBe(PlatformInvoice::STATUS_OPEN)
        ->and($invoice->provider_reference)->toStartWith((string) $invoice->number)
        ->and(data_get($invoice->payment_details, 'pix_copia_e_cola'))->toBe('00020101PIX-RECOVERED')
        ->and(data_get($invoice->metadata, 'references'))->toBe([$invoice->provider_reference])
        ->and(Arr::only((array) $invoice->metadata, ['issue_error', 'issue_attempts', 'pending_refs']))->toBe([])
        ->and(recoverySent('PUT', EFI_PIX.'/v2/cobv/'))->toBe(1)
        ->and(recoverySent('GET', EFI_PIX.'/v2/cobv/'.$invoice->provider_reference))->toBe(1)
        ->and(recoveryAudited('platform.invoice.recovered'))->toBe(1)
        ->and(recoveryAudited('platform.invoice.issued'))->toBe(0);
});

it('keeps the boleto Efí created when the answer to the creation is lost, found by the number of the invoice', function () {
    Http::fake([
        EFI_CHARGES.'/v1/charge/one-step' => Http::failedConnection('cURL error 52: Empty reply from server'),
        EFI_CHARGES.'/v1/charges*' => fn (Request $request) => Http::response(['code' => 200, 'data' => [recoveryListed(3003, recoveryQuery($request)['custom_id'] ?? null)]]),
        EFI_CHARGES.'/v1/charge/3003' => fn () => Http::response(['code' => 200, 'data' => recoveryBillet(3003)]),
    ]);
    efiFake();

    $invoice = PlatformBilling::subscribe(efiTenant(), 'pro', 'monthly')['invoice'];

    expect(PlatformBilling::isBoleto($invoice))->toBeTrue()
        ->and($invoice->provider_reference)->toBe('3003')
        ->and($invoice->payment_details)->toMatchArray([
            'linha_digitavel' => '36490.00019 00000.000001 00000.000000 1 98760000003003',
            'pix_copia_e_cola' => '00020101BOLIX3003',
        ])
        ->and(Arr::only((array) $invoice->metadata, ['issue_error', 'issue_attempts', 'boleto_pending_since']))->toBe([])
        ->and(recoverySent('POST', EFI_CHARGES.'/v1/charge/one-step'))->toBe(1)
        ->and(recoveryAudited('platform.invoice.recovered'))->toBe(1);
    Http::assertSent(function (Request $request) use ($invoice) {
        $query = recoveryQuery($request);

        return $request->method() === 'GET' && str_starts_with($request->url(), EFI_CHARGES.'/v1/charges?')
            && $query['charge_type'] === 'billet' && $query['custom_id'] === $invoice->number
            && $query['begin_date'] === now()->subDay()->toDateString() && $query['end_date'] === now()->addDay()->toDateString();
    });
    Queue::assertPushed(\App\Jobs\PlatformNoticeJob::class);
});

it('sends a charge again only when the connection never left, and a reading after any connection error', function () {
    Http::fake([
        EFI_CHARGES.'/v1/authorize' => Http::response(['access_token' => 'charges-token', 'expires_in' => 600]),
        EFI_CHARGES.'/v1/charge/one-step' => Http::sequence()
            ->pushFailedConnection('cURL error 7: Failed to connect to cobrancas-h.api.efipay.com.br port 443: Connection refused')
            ->push(['code' => 200, 'data' => ['charge_id' => 2002, 'status' => 'waiting']])
            ->pushFailedConnection(RECOVERY_TIMEOUT)
            ->push(['code' => 200, 'data' => ['charge_id' => 2003, 'status' => 'waiting']]),
        EFI_CHARGES.'/v1/charge/2002' => Http::sequence()
            ->pushFailedConnection(RECOVERY_TIMEOUT)
            ->push(['code' => 200, 'data' => ['charge_id' => 2002, 'status' => 'waiting']]),
    ]);
    $client = new EfiClient;

    // Connection refused: nothing reached Efí, so the boleto is asked for again.
    expect($client->createBoleto(['items' => []])['charge_id'])->toBe(2002)
        ->and(recoverySent('POST', EFI_CHARGES.'/v1/charge/one-step'))->toBe(2);

    // A timeout after sending: Efí may have created it, so it is not asked for again.
    expect(fn () => $client->createBoleto(['items' => []]))->toThrow(ConnectionException::class, 'cURL error 28');
    expect(recoverySent('POST', EFI_CHARGES.'/v1/charge/one-step'))->toBe(3);

    // Readings go again after a timeout, as before.
    expect($client->charge('2002')['charge_id'])->toBe(2002)
        ->and(recoverySent('GET', EFI_CHARGES.'/v1/charge/2002'))->toBe(2);

    $psr = new PsrRequest('POST', EFI_CHARGES.'/v1/charge/one-step');
    $refused = new EfiException('Efí POST /v1/charge/one-step failed (HTTP 400).');
    $refused->status = 400;
    $failed = new EfiException('Efí POST /v1/charge/one-step failed (HTTP 502).');
    $failed->status = 502;
    expect(EfiClient::neverSent(new ConnectionException('Connection refused', 0, new GuzzleConnectException('Connection refused', $psr, null, ['errno' => 7]))))->toBeTrue()
        ->and(EfiClient::neverSent(new ConnectionException('Timed out', 0, new GuzzleConnectException('Timed out', $psr, null, ['errno' => 28]))))->toBeFalse()
        ->and(EfiClient::neverSent(new ConnectionException('cURL error 6: Could not resolve host: cobrancas-h.api.efipay.com.br')))->toBeTrue()
        ->and(EfiClient::neverSent(new ConnectionException('cURL error 52: Empty reply from server')))->toBeFalse()
        ->and(EfiClient::neverSent(new ConnectionException('cURL error 56: Recv failure: Connection reset by peer')))->toBeFalse()
        ->and(EfiClient::outcomeUnknown(new ConnectionException('cURL error 56: Recv failure: Connection reset by peer')))->toBeTrue()
        ->and(EfiClient::outcomeUnknown($failed))->toBeTrue()
        ->and(EfiClient::outcomeUnknown(new EfiException('Efí did not return the charge id (charge_id).')))->toBeTrue()
        ->and(EfiClient::outcomeUnknown($refused))->toBeFalse()
        ->and(EfiClient::refused($refused))->toBeTrue()
        ->and(EfiClient::refused($failed))->toBeFalse();
});

it('looks for no boleto when Efí refuses it, and forgets the attempt', function () {
    Http::fake([
        EFI_CHARGES.'/v1/charge/one-step' => Http::response(['code' => 3500034, 'error' => 'validation_error', 'error_description' => ['property' => '/payment/banking_billet/customer/phone_number', 'message' => 'O campo não atende o formato']], 400),
    ]);
    efiFake();
    $tenant = efiTenant();

    expect(fn () => PlatformBilling::subscribe($tenant, 'pro', 'monthly'))->toThrow(EfiException::class, 'phone_number');

    $invoice = PlatformInvoice::query()->where('team_id', $tenant->team_id)->sole();
    expect($invoice->provider_reference)->toBeNull()
        ->and(data_get($invoice->metadata, 'issue_error'))->toContain('phone_number')
        ->and(data_get($invoice->metadata, 'issue_attempts'))->toBe(1)
        ->and(data_get($invoice->metadata, 'boleto_pending_since'))->toBeNull()
        ->and(recoverySent('GET', EFI_CHARGES.'/v1/charges'))->toBe(0);

    // An earlier attempt without an answer may have created a boleto: its mark stays.
    $earlier = now()->subHours(2)->toIso8601String();
    $invoice->forceFill(['metadata' => [...$invoice->metadata, 'boleto_pending_since' => $earlier]])->save();
    expect(fn () => PlatformBilling::issue($invoice->fresh()))->toThrow(EfiException::class, 'phone_number');
    expect(data_get($invoice->fresh()->metadata, 'boleto_pending_since'))->toBe($earlier)
        ->and(data_get($invoice->fresh()->metadata, 'issue_attempts'))->toBe(2)
        // Looked for once, before asking for the new boleto; not after the refusal.
        ->and(recoverySent('GET', EFI_CHARGES.'/v1/charges'))->toBe(1);
});

it('looks for no Pix charge when Efí refuses it, and forgets its txid', function () {
    Http::fake([
        EFI_PIX.'/v2/cobv/*' => fn (Request $request) => $request->method() === 'PUT'
            ? Http::response(['nome' => 'valor_invalido', 'mensagem' => 'A requisição não respeita o schema.'], 400)
            : Http::response(['nome' => 'cobranca_nao_encontrada', 'mensagem' => 'Cobrança não encontrada para o txid informado.'], 404),
    ]);
    efiFake();
    $tenant = efiPixTenant();

    expect(fn () => PlatformBilling::subscribe($tenant, 'pro', 'monthly'))->toThrow(EfiException::class, 'não respeita o schema');

    $invoice = PlatformInvoice::query()->where('team_id', $tenant->team_id)->sole();
    expect($invoice->provider_reference)->toBeNull()
        ->and(data_get($invoice->metadata, 'issue_error'))->toContain('HTTP 400')
        ->and(data_get($invoice->metadata, 'pending_refs'))->toBeNull()
        ->and(recoverySent('GET', EFI_PIX.'/v2/cobv/'))->toBe(0);

    // The txid of an earlier attempt without an answer stays; the refused one goes.
    $earlier = recoveryTxid($invoice);
    $invoice->forceFill(['metadata' => [...$invoice->metadata, 'pending_refs' => [$earlier]]])->save();
    expect(fn () => PlatformBilling::issue($invoice->fresh()))->toThrow(EfiException::class, 'não respeita o schema');
    expect(data_get($invoice->fresh()->metadata, 'pending_refs'))->toBe([$earlier])
        ->and(recoverySent('GET', EFI_PIX.'/v2/cobv/'))->toBe(1)
        ->and(recoverySent('GET', EFI_PIX.'/v2/cobv/'.$earlier))->toBe(1);
});

it('uses at the next attempt the Pix charge an attempt without an answer created, paid or not', function (string $status, string $invoiceStatus) {
    $GLOBALS['recoveryPixLookup'] = 503;
    Http::fake([
        EFI_PIX.'/v2/cobv/*' => function (Request $request) use ($status) {
            if ($request->method() === 'PUT') {
                return Http::failedConnection(RECOVERY_TIMEOUT)($request);
            }

            return $GLOBALS['recoveryPixLookup'] === 200
                ? Http::response(recoveryDueCharge($request, ['status' => $status, 'pix' => $status === 'CONCLUIDA' ? [['endToEndId' => 'E9', 'valor' => '149.90', 'horario' => '2026-12-01T12:00:00Z']] : []]))
                : Http::response(['nome' => 'erro_aplicacao', 'mensagem' => 'Serviço indisponível.'], 503);
        },
    ]);
    efiFake();
    $tenant = efiPixTenant();

    // The creation times out and Efí can not tell whether the charge exists.
    expect(fn () => PlatformBilling::subscribe($tenant, 'pro', 'monthly'))->toThrow(ConnectionException::class);
    $invoice = PlatformInvoice::query()->where('team_id', $tenant->team_id)->sole();
    $txid = (string) data_get($invoice->metadata, 'pending_refs.0');
    expect($invoice->provider_reference)->toBeNull()
        ->and($txid)->toStartWith((string) $invoice->number)
        ->and(data_get($invoice->metadata, 'issue_error'))->toContain('cURL error 28');

    // The reconciliation finds it instead of creating another.
    $GLOBALS['recoveryPixLookup'] = 200;
    PlatformBilling::reconcileOpen();

    $invoice->refresh();
    expect($invoice->provider_reference)->toBe($txid)
        ->and($invoice->status)->toBe($invoiceStatus)
        ->and(recoverySent('PUT', EFI_PIX.'/v2/cobv/'))->toBe(1)
        ->and(Arr::only((array) $invoice->metadata, ['issue_error', 'issue_attempts', 'pending_refs']))->toBe([])
        ->and(recoveryAudited('platform.invoice.recovered'))->toBe(1);
    if ($invoiceStatus === PlatformInvoice::STATUS_PAID) {
        expect($invoice->amount_paid_cents)->toBe(14990)
            ->and($invoice->payment_method)->toBe('PIX')
            ->and($tenant->fresh()->plan)->toBe('pro');
    }
})->with([
    'still to be paid' => ['ATIVA', PlatformInvoice::STATUS_OPEN],
    'already paid' => ['CONCLUIDA', PlatformInvoice::STATUS_PAID],
]);

it('creates no Pix charge while Efí can not say whether an earlier attempt created one', function () {
    Http::fake([
        EFI_PIX.'/v2/cobv/*' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['nome' => 'erro_aplicacao', 'mensagem' => 'Serviço indisponível.'], 503)
            : Http::response(recoveryDueCharge($request)),
    ]);
    efiFake();
    $invoice = recoveryInvoice(efiPixTenant());
    $txid = recoveryTxid($invoice);
    $invoice->forceFill(['metadata' => [...$invoice->metadata, 'pending_refs' => [$txid], 'issue_attempts' => 1]])->save();

    expect(fn () => PlatformBilling::issue($invoice->fresh()))->toThrow(EfiException::class, 'HTTP 503');

    $invoice->refresh();
    expect($invoice->provider_reference)->toBeNull()
        ->and(recoverySent('PUT', EFI_PIX.'/v2/cobv/'))->toBe(0)
        ->and(data_get($invoice->metadata, 'pending_refs'))->toBe([$txid])
        ->and(data_get($invoice->metadata, 'issue_attempts'))->toBe(2)
        ->and(data_get($invoice->metadata, 'issue_error'))->toContain('HTTP 503');
});

it('keeps the boleto paid, or else the newest, and cancels the other ones not paid', function (string $olderStatus, string $kept, string $cancelled, string $invoiceStatus) {
    Http::fake([
        EFI_CHARGES.'/v1/charge/one-step' => Http::failedConnection(RECOVERY_TIMEOUT),
        EFI_CHARGES.'/v1/charges*' => fn (Request $request) => Http::response(['code' => 200, 'data' => [
            [...recoveryListed(3004, recoveryQuery($request)['custom_id'] ?? null), 'created_at' => now()->toDateTimeString()],
            [...recoveryListed(3003, recoveryQuery($request)['custom_id'] ?? null, $olderStatus), 'created_at' => now()->subMinutes(5)->toDateTimeString()],
            [...recoveryListed(3002, recoveryQuery($request)['custom_id'] ?? null, 'canceled'), 'created_at' => now()->subMinutes(9)->toDateTimeString()],
        ]]),
        EFI_CHARGES.'/v1/charge/3003' => fn () => Http::response(['code' => 200, 'data' => recoveryBillet(3003, ['status' => $olderStatus])]),
        EFI_CHARGES.'/v1/charge/3004' => fn () => Http::response(['code' => 200, 'data' => recoveryBillet(3004)]),
    ]);
    efiFake();

    $invoice = PlatformBilling::subscribe(efiTenant(), 'pro', 'monthly')['invoice']->fresh();

    expect($invoice->provider_reference)->toBe($kept)
        ->and($invoice->status)->toBe($invoiceStatus)
        ->and(data_get($invoice->metadata, 'references'))->toEqualCanonicalizing(['3003', '3004']);
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->url() === EFI_CHARGES."/v1/charge/{$cancelled}/cancel");
    Http::assertNotSent(fn (Request $request) => in_array($request->url(), [EFI_CHARGES."/v1/charge/{$kept}/cancel", EFI_CHARGES.'/v1/charge/3002/cancel'], true));
})->with([
    'none paid: the newest' => ['waiting', '3004', '3003', PlatformInvoice::STATUS_OPEN],
    'one paid: that one' => ['paid', '3003', '3004', PlatformInvoice::STATUS_PAID],
]);

it('ignores a boleto whose custom_id is the number of another invoice', function () {
    Http::fake([
        EFI_CHARGES.'/v1/charge/4007' => fn () => Http::response(['code' => 200, 'data' => recoveryBillet(4007, ['status' => 'paid', 'custom_id' => 'HR-OTHER'])]),
    ]);
    efiFake();
    $invoice = PlatformBilling::subscribe(efiTenant(), 'pro', 'monthly')['invoice'];

    PlatformBilling::syncReference($invoice->fresh(), '4007', 14990);

    expect($invoice->fresh()->status)->toBe(PlatformInvoice::STATUS_OPEN)
        ->and($invoice->fresh()->provider_reference)->toBe('1002');
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/cancel'));
});

it('uses at the next attempt the boleto an attempt without an answer created', function () {
    $GLOBALS['recoveryListing'] = 500;
    Http::fake([
        EFI_CHARGES.'/v1/charge/one-step' => Http::failedConnection('cURL error 56: Recv failure: Connection reset by peer'),
        EFI_CHARGES.'/v1/charges*' => fn (Request $request) => $GLOBALS['recoveryListing'] === 200
            ? Http::response(['code' => 200, 'data' => [recoveryListed(3003, recoveryQuery($request)['custom_id'] ?? null)]])
            : Http::response(['code' => 500, 'error' => 'internal_server_error', 'error_description' => 'Erro interno.'], 500),
        EFI_CHARGES.'/v1/charge/3003' => fn () => Http::response(['code' => 200, 'data' => recoveryBillet(3003)]),
    ]);
    efiFake();
    $tenant = efiTenant();

    expect(fn () => PlatformBilling::subscribe($tenant, 'pro', 'monthly'))->toThrow(ConnectionException::class);
    $invoice = PlatformInvoice::query()->where('team_id', $tenant->team_id)->sole();
    expect($invoice->provider_reference)->toBeNull()
        ->and(data_get($invoice->metadata, 'boleto_pending_since'))->not->toBeNull()
        ->and(data_get($invoice->metadata, 'issue_error'))->toContain('cURL error 56');

    $GLOBALS['recoveryListing'] = 200;
    PlatformBilling::reconcileOpen();

    $invoice->refresh();
    expect($invoice->provider_reference)->toBe('3003')
        ->and(data_get($invoice->payment_details, 'linha_digitavel'))->toBe('36490.00019 00000.000001 00000.000000 1 98760000003003')
        ->and(recoverySent('POST', EFI_CHARGES.'/v1/charge/one-step'))->toBe(1)
        ->and(Arr::only((array) $invoice->metadata, ['issue_error', 'issue_attempts', 'boleto_pending_since']))->toBe([]);
});

it('settles an invoice when the Pix paid is the charge of an attempt whose answer was lost', function () {
    efiFake();
    $tenant = efiPixTenant();
    $invoice = recoveryInvoice($tenant);
    $txid = recoveryTxid($invoice);
    $invoice->forceFill(['metadata' => [...$invoice->metadata, 'pending_refs' => [$txid], 'issue_error' => RECOVERY_TIMEOUT, 'issue_attempts' => 1]])->save();

    $this->postJson(EFI_HOOK.'/pix', ['pix' => [['txid' => $txid, 'endToEndId' => 'E7', 'valor' => '149.90']]])
        ->assertOk()->assertJson(['received' => 1]);
    Queue::assertPushed(PlatformSyncInvoiceJob::class, fn (PlatformSyncInvoiceJob $job) => $job->invoiceId === $invoice->id && $job->reference === $txid);
    expect((new PlatformSyncInvoiceJob($invoice->id, 0, null, $txid))->uniqueId())->toBe($invoice->id.':'.$txid)
        ->and((new PlatformSyncInvoiceJob($invoice->id))->uniqueId())->toBe((string) $invoice->id);

    efiFake(dueCharge: ['status' => 'CONCLUIDA', 'pix' => [['endToEndId' => 'E7', 'txid' => $txid, 'valor' => '149.90', 'horario' => '2026-12-02T09:00:00Z']]]);
    (new PlatformSyncInvoiceJob($invoice->id, 0, null, $txid))->handle();

    $invoice->refresh();
    expect($invoice->status)->toBe(PlatformInvoice::STATUS_PAID)
        ->and($invoice->provider_reference)->toBe($txid)
        ->and($invoice->amount_paid_cents)->toBe(14990)
        ->and($invoice->payment_method)->toBe('PIX')
        ->and(Arr::only((array) $invoice->metadata, ['issue_error', 'issue_attempts', 'pending_refs']))->toBe([])
        ->and($tenant->fresh()->plan)->toBe('pro');
});

it('settles an invoice by a boleto it did not know, found by its custom_id, and cancels the current boleto', function () {
    Http::fake([
        EFI_CHARGES.'/v1/charge/4004' => fn () => Http::response(['code' => 200, 'data' => recoveryBillet(4004, ['status' => 'paid', 'custom_id' => $GLOBALS['recoveryNumber']])]),
    ]);
    efiFake();
    $tenant = efiTenant();
    $invoice = PlatformBilling::subscribe($tenant, 'pro', 'monthly')['invoice'];
    $GLOBALS['recoveryNumber'] = $invoice->number;
    efiFake(notification: [['identifiers' => ['charge_id' => 4004], 'custom_id' => $invoice->number, 'status' => ['current' => 'paid', 'previous' => 'waiting'], 'value' => 15290]]);

    $this->post(EFI_HOOK.'/charges', ['notification' => 'd1b5ff34-2f4e-4a6b-9b0b-3c0c6bd1a0f2'])->assertOk()->assertJson(['received' => 1]);
    Queue::assertPushed(PlatformSyncInvoiceJob::class, fn (PlatformSyncInvoiceJob $job) => $job->invoiceId === $invoice->id && $job->reference === '4004' && $job->amountPaidCents === 15290);

    (new PlatformSyncInvoiceJob($invoice->id, 0, 15290, '4004'))->handle();

    $invoice->refresh();
    expect($invoice->status)->toBe(PlatformInvoice::STATUS_PAID)
        ->and($invoice->provider_reference)->toBe('4004')
        ->and($invoice->amount_paid_cents)->toBe(15290)
        ->and($invoice->payment_method)->toBe('BOLETO')
        ->and(data_get($invoice->metadata, 'references'))->toBe(['1002', '4004'])
        ->and($tenant->fresh()->plan)->toBe('pro');
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->url() === EFI_CHARGES.'/v1/charge/1002/cancel');
});

it('finds the invoice of a boleto by the custom_id Efí gives when the notification has none', function () {
    Http::fake([
        EFI_CHARGES.'/v1/charge/4005' => fn () => Http::response(['code' => 200, 'data' => recoveryBillet(4005, ['custom_id' => $GLOBALS['recoveryNumber']])]),
    ]);
    efiFake();
    $invoice = PlatformBilling::subscribe(efiTenant(), 'pro', 'monthly')['invoice'];
    $GLOBALS['recoveryNumber'] = $invoice->number;
    efiFake(notification: [['identifiers' => ['charge_id' => 4005], 'status' => ['current' => 'waiting', 'previous' => 'new']]]);

    $this->post(EFI_HOOK.'/charges', ['notification' => 'f1b5ff34-2f4e-4a6b-9b0b-3c0c6bd1a0f4'])->assertOk()->assertJson(['received' => 1]);

    Queue::assertPushed(PlatformSyncInvoiceJob::class, fn (PlatformSyncInvoiceJob $job) => $job->invoiceId === $invoice->id && $job->reference === '4005' && is_null($job->amountPaidCents));
});

it('cancels a duplicate boleto not paid and records a payment made twice for the operator', function () {
    Http::fake([
        EFI_CHARGES.'/v1/charge/5005' => fn () => Http::response(['code' => 200, 'data' => recoveryBillet(5005, ['custom_id' => $GLOBALS['recoveryNumber']])]),
        EFI_CHARGES.'/v1/charge/6006' => fn () => Http::response(['code' => 200, 'data' => recoveryBillet(6006, ['status' => 'paid', 'custom_id' => $GLOBALS['recoveryNumber']])]),
    ]);
    efiFake();
    Exceptions::fake();
    $invoice = PlatformBilling::subscribe(efiTenant(), 'pro', 'monthly')['invoice'];
    $GLOBALS['recoveryNumber'] = $invoice->number;

    // A second boleto of the invoice, not paid: cancelled at Efí, the invoice keeps its own.
    PlatformBilling::syncReference($invoice->fresh(), '5005');
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->url() === EFI_CHARGES.'/v1/charge/5005/cancel');
    expect($invoice->fresh()->provider_reference)->toBe('1002')
        ->and($invoice->fresh()->status)->toBe(PlatformInvoice::STATUS_OPEN);

    // Paid with its boleto, and later with another one: the operator refunds one of them.
    efiFake(['status' => 'paid']);
    PlatformBilling::sync($invoice->fresh(), 14990);
    efiFake(['status' => 'paid'], notification: [['identifiers' => ['charge_id' => 6006], 'custom_id' => $invoice->number, 'status' => ['current' => 'paid'], 'value' => 14990]]);
    $this->post(EFI_HOOK.'/charges', ['notification' => 'e1b5ff34-2f4e-4a6b-9b0b-3c0c6bd1a0f3'])->assertOk()->assertJson(['received' => 1]);
    (new PlatformSyncInvoiceJob($invoice->id, 0, 14990, '6006'))->handle();
    // The same notice again records nothing new.
    (new PlatformSyncInvoiceJob($invoice->id, 0, 14990, '6006'))->handle();

    $invoice->refresh();
    expect($invoice->status)->toBe(PlatformInvoice::STATUS_PAID)
        ->and($invoice->provider_reference)->toBe('1002')
        ->and(data_get($invoice->metadata, 'double_payments'))->toHaveCount(1)
        ->and(data_get($invoice->metadata, 'double_payments.0.reference'))->toBe('6006')
        ->and(data_get($invoice->metadata, 'double_payments.0.amount_cents'))->toBe(14990)
        ->and(recoveryAudited('platform.invoice.double_payment'))->toBe(1);
    Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), 'paid twice') && str_contains($e->getMessage(), '6006'));

    efiOperator();
    Livewire::test(AdminBilling::class)->assertSee('Paid twice (charge 6006): refund one of the payments through Efí');
});

it('settles the invoice with a pending Pix charge already paid instead of issuing another', function () {
    efiFake();
    $tenant = efiPixTenant();
    $invoice = recoveryInvoice($tenant);
    $txid = recoveryTxid($invoice);
    $invoice->forceFill(['metadata' => [...$invoice->metadata, 'pending_refs' => [$txid], 'issue_error' => RECOVERY_TIMEOUT, 'issue_attempts' => 1]])->save();
    efiFake(dueCharge: ['status' => 'CONCLUIDA', 'pix' => [['endToEndId' => 'E8', 'txid' => $txid, 'valor' => '149.90', 'horario' => '2026-12-02T10:00:00Z']]]);

    PlatformBilling::reissue($invoice->fresh());

    $invoice->refresh();
    expect($invoice->status)->toBe(PlatformInvoice::STATUS_PAID)
        ->and($invoice->provider_reference)->toBe($txid)
        ->and(recoverySent('PUT', EFI_PIX.'/v2/cobv/'))->toBe(0)
        ->and(Arr::only((array) $invoice->metadata, ['issue_error', 'pending_refs', 'boleto_pending_since']))->toBe([])
        ->and($tenant->fresh()->plan)->toBe('pro');
});

it('settles the invoice with a pending boleto already paid instead of issuing another', function () {
    Http::fake([
        EFI_CHARGES.'/v1/charges*' => fn (Request $request) => Http::response(['code' => 200, 'data' => [recoveryListed(7007, recoveryQuery($request)['custom_id'] ?? null, 'paid')]]),
        EFI_CHARGES.'/v1/charge/7007' => fn () => Http::response(['code' => 200, 'data' => recoveryBillet(7007, ['status' => 'paid', 'custom_id' => $GLOBALS['recoveryNumber']])]),
    ]);
    efiFake();
    $tenant = efiTenant();
    $invoice = recoveryInvoice($tenant, ['boleto_pending_since' => now()->subHour()->toIso8601String(), 'issue_error' => RECOVERY_TIMEOUT, 'issue_attempts' => 1]);
    $GLOBALS['recoveryNumber'] = $invoice->number;

    PlatformBilling::reissue($invoice->fresh());

    $invoice->refresh();
    expect($invoice->status)->toBe(PlatformInvoice::STATUS_PAID)
        ->and($invoice->provider_reference)->toBe('7007')
        ->and($invoice->payment_method)->toBe('BOLETO')
        ->and(recoverySent('POST', EFI_CHARGES.'/v1/charge/one-step'))->toBe(0)
        ->and(Arr::only((array) $invoice->metadata, ['issue_error', 'pending_refs', 'boleto_pending_since']))->toBe([]);
});

it('cancels a pending Pix charge not paid before the new charge of a reissue', function () {
    efiFake();
    $tenant = efiPixTenant();
    $invoice = recoveryInvoice($tenant);
    $txid = recoveryTxid($invoice);
    $invoice->forceFill(['metadata' => [...$invoice->metadata, 'pending_refs' => [$txid], 'issue_error' => RECOVERY_TIMEOUT, 'issue_attempts' => 1]])->save();

    $reissued = PlatformBilling::reissue($invoice->fresh());

    expect(PlatformBilling::isPix($reissued))->toBeTrue()
        ->and($reissued->status)->toBe(PlatformInvoice::STATUS_OPEN)
        ->and($reissued->provider_reference)->not->toBe($txid)
        ->and($reissued->provider_reference)->toStartWith((string) $invoice->number)
        ->and(data_get($reissued->metadata, 'references'))->toBe([$txid, $reissued->provider_reference])
        ->and(Arr::only((array) $reissued->metadata, ['issue_error', 'pending_refs', 'boleto_pending_since']))->toBe([]);
    $calls = Http::recorded(fn (Request $request) => str_starts_with($request->url(), EFI_PIX.'/v2/cobv/'))
        ->map(fn (array $pair) => $pair[0]->method().' '.basename((string) parse_url($pair[0]->url(), PHP_URL_PATH)))
        ->values()->all();
    expect($calls)->toBe(["GET {$txid}", "PATCH {$txid}", 'PUT '.$reissued->provider_reference]);
});

it('issues the boleto when the listing of Efí fails', function () {
    Http::fake([
        EFI_CHARGES.'/v1/charges*' => Http::failedConnection('cURL error 7: Failed to connect to cobrancas-h.api.efipay.com.br port 443: Connection refused'),
    ]);
    efiFake();
    $tenant = efiTenant();
    $invoice = recoveryInvoice($tenant, ['boleto_pending_since' => now()->subHour()->toIso8601String(), 'issue_error' => RECOVERY_TIMEOUT, 'issue_attempts' => 1]);

    $issued = PlatformBilling::issue($invoice->fresh());

    expect($issued->provider_reference)->toBe('1002')
        ->and(data_get($issued->payment_details, 'linha_digitavel'))->not->toBeNull()
        ->and(Arr::only((array) $issued->metadata, ['issue_error', 'issue_attempts', 'boleto_pending_since']))->toBe([])
        ->and(recoverySent('GET', EFI_CHARGES.'/v1/charges'))->toBeGreaterThan(0)
        ->and(recoverySent('POST', EFI_CHARGES.'/v1/charge/one-step'))->toBe(1)
        ->and(recoveryAudited('platform.invoice.issued'))->toBe(1);
});

it('cancels at Efí the pending charges of an invoice it cancels', function () {
    efiFake();
    $invoice = recoveryInvoice(efiPixTenant());
    $txid = recoveryTxid($invoice);
    $invoice->forceFill(['metadata' => [...$invoice->metadata, 'pending_refs' => [$txid], 'issue_error' => RECOVERY_TIMEOUT, 'issue_attempts' => 1]])->save();

    PlatformBilling::cancelInvoice($invoice->fresh());

    $invoice->refresh();
    expect($invoice->status)->toBe(PlatformInvoice::STATUS_VOID)
        ->and(data_get($invoice->metadata, 'void_reason'))->toBe('superseded')
        // A payment of it would still find the invoice.
        ->and(data_get($invoice->metadata, 'references'))->toBe([$txid])
        ->and(Arr::only((array) $invoice->metadata, ['pending_refs', 'boleto_pending_since']))->toBe([])
        ->and(PlatformBilling::invoiceOfReference($txid)?->id)->toBe($invoice->id)
        ->and(recoveryAudited('platform.invoice.cancelled'))->toBe(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH' && $request->url() === EFI_PIX.'/v2/cobv/'.$txid
        && $request['status'] === 'REMOVIDA_PELO_USUARIO_RECEBEDOR');
});

it('settles instead of cancelling an invoice whose pending boleto was paid', function () {
    Http::fake([
        EFI_CHARGES.'/v1/charges*' => fn (Request $request) => Http::response(['code' => 200, 'data' => [recoveryListed(8008, recoveryQuery($request)['custom_id'] ?? null, 'paid')]]),
        EFI_CHARGES.'/v1/charge/8008' => fn () => Http::response(['code' => 200, 'data' => recoveryBillet(8008, ['status' => 'paid', 'custom_id' => $GLOBALS['recoveryNumber']])]),
    ]);
    efiFake();
    $tenant = efiTenant();
    $invoice = recoveryInvoice($tenant, ['boleto_pending_since' => now()->subHour()->toIso8601String()]);
    $GLOBALS['recoveryNumber'] = $invoice->number;

    PlatformBilling::cancelInvoice($invoice);

    expect($invoice->status)->toBe(PlatformInvoice::STATUS_PAID)
        ->and($invoice->provider_reference)->toBe('8008')
        ->and($tenant->fresh()->plan)->toBe('pro')
        ->and(recoveryAudited('platform.invoice.cancelled'))->toBe(0);
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/cancel'));
});

it('moves to the replacement plan a customer whose invoice of a deleted plan turns out paid', function () {
    Http::fake([
        EFI_CHARGES.'/v1/charges*' => fn (Request $request) => Http::response(['code' => 200, 'data' => [recoveryListed(9009, recoveryQuery($request)['custom_id'] ?? null, 'paid')]]),
        EFI_CHARGES.'/v1/charge/9009' => fn () => Http::response(['code' => 200, 'data' => recoveryBillet(9009, ['status' => 'paid', 'custom_id' => $GLOBALS['recoveryNumber']])]),
    ]);
    efiFake();
    $tenant = efiTenant();
    efiOperator();
    Livewire::test(AdminPlans::class)
        ->call('create', 'basic')
        ->set('plan.name', 'Plano Antigo')
        ->set('plan.price_monthly', '19,90')
        ->call('save')
        ->assertHasNoErrors();
    $invoice = PlatformBilling::createInvoice($tenant, PlatformInvoice::TYPE_SUBSCRIPTION, 'plano_antigo', 'monthly', now(), now()->addMonth(), [PlatformBilling::planLine('plano_antigo', 'monthly', 1990)]);
    $invoice->forceFill(['metadata' => [...(array) $invoice->metadata, 'boleto_pending_since' => now()->subHour()->toIso8601String()]])->save();
    $GLOBALS['recoveryNumber'] = $invoice->number;

    Livewire::test(AdminPlans::class)
        ->call('confirmDelete', 'plano_antigo')
        ->set('replacement', 'basic')
        ->call('delete')
        ->assertHasNoErrors();

    expect($invoice->fresh()->status)->toBe(PlatformInvoice::STATUS_PAID)
        ->and($tenant->fresh()->plan)->toBe('basic');
});
