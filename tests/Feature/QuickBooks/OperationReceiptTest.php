<?php

use App\Models\Location;
use App\Support\QuickBooks\QuickBooksClient;
use App\Support\QuickBooks\QuickBooksUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

test('a lost invoice response keeps one receipt and a confirmed retry reads the original invoice', function () {
    $connection = connectQuickBooksFor(Location::factory()->create(), '12345');
    $body = ['CustomerRef' => ['value' => '7'], 'Line' => [['Amount' => 20]], 'DueDate' => '2026-12-20'];
    $reply = ['Invoice' => ['Id' => '51', 'CustomerRef' => ['value' => '7'], 'TotalAmt' => 21, 'TxnTaxDetail' => ['TotalTax' => 1]]];
    Http::fakeSequence()->pushStatus(503)->push($reply)->push($reply);
    $post = fn () => app(QuickBooksClient::class)->post($connection, 'invoice', $body, intent: 'job:42:final:after:0');

    expect($post)->toThrow(QuickBooksUnavailable::class);
    $receipt = DB::table('quickbooks_operations')->sole();
    expect($receipt->outcome)->toBe('pending');
    expect($receipt->remote_id)->toBeNull();
    expect($receipt->subject_id)->toBe(42);
    expect($receipt->realm_hash)->toBe(hash('sha256', '12345'));
    expect($receipt->payload_hash)->toBe(hash('sha256', json_encode(['CustomerRef' => ['value' => '7'], 'Line' => [['Amount' => 20]]], JSON_THROW_ON_ERROR)));

    $body['DueDate'] = '2026-12-21';
    app(QuickBooksClient::class)->post($connection, 'invoice', $body, intent: 'job:42:final:after:0');
    expect($post())->toBe($reply);

    $confirmed = DB::table('quickbooks_operations')->sole();
    expect($confirmed->id)->toBe($receipt->id);
    expect($confirmed->remote_id)->toBe('51');
    expect($confirmed->outcome)->toBe('confirmed');
    [$first, $second, $third] = Http::recorded();
    expect($first[0]->url())->toContain('requestid='.$receipt->request_id);
    expect($second[0]->url())->toContain('requestid='.$receipt->request_id);
    expect($third[0]->method())->toBe('GET');
    expect($third[0]->url())->toContain('/invoice/51?');
});

test('a pending payment cannot be retried for a different amount under the same intent', function () {
    $connection = connectQuickBooksFor(Location::factory()->create(), '12345');
    Http::fakeSequence()->pushStatus(503);
    $pay = fn (int $amount) => app(QuickBooksClient::class)->post($connection, 'payment', [
        'CustomerRef' => ['value' => '7'], 'Line' => [['Amount' => $amount]],
    ], intent: 'payment:17');

    expect(fn () => $pay(20))->toThrow(QuickBooksUnavailable::class);
    expect(fn () => $pay(25))->toThrow(QuickBooksUnavailable::class, 'The original QuickBooks request has changed.');

    Http::assertSentCount(1);
    $receipt = DB::table('quickbooks_operations')->sole();
    expect($receipt->subject_id)->toBe(17);
    expect($receipt->outcome)->toBe('pending');
});

test('the invoice send must confirm both the requested invoice and EmailSent', function (array $reply) {
    $connection = connectQuickBooksFor(Location::factory()->create(), '12345');
    Http::fakeSequence()->push(['Invoice' => $reply]);

    expect(fn () => app(QuickBooksClient::class)->email($connection, 'invoice/51', 'sample@example.test'))
        ->toThrow(QuickBooksUnavailable::class, 'QuickBooks did not confirm delivery');

    Http::assertSentCount(1);
    $this->assertDatabaseCount('quickbooks_operations', 0);
})->with([
    'another invoice' => [['Id' => '52', 'EmailStatus' => 'EmailSent']],
    'unsent' => [['Id' => '51', 'EmailStatus' => 'NeedToSend']],
    'missing status' => [['Id' => '51']],
    'missing id' => [['EmailStatus' => 'EmailSent']],
]);
