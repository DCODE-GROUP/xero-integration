<?php

use Carbon\Carbon;
use Dcodegroup\XeroIntegration\Data\PayrollAU\XeroPayRunData;
use Dcodegroup\XeroIntegration\Enums\XeroPayRunStatusEnum;
use Dcodegroup\XeroIntegration\Exceptions\XeroIntegrationException;
use Dcodegroup\XeroIntegration\Exceptions\XeroValidationException;
use Dcodegroup\XeroIntegration\Http\Saloon\Requests\ListXeroRecordsRequest;
use Dcodegroup\XeroIntegration\Http\Saloon\Requests\SaveXeroRecordRequest;
use Dcodegroup\XeroIntegration\Models\XeroToken;
use Illuminate\Support\Facades\Cache;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

/**
 * Fake Xero's pay run endpoints, logging each request as "METHOD path body".
 *
 * @param  array<int, string>  $log
 * @param  callable(string, string, array<int|string, mixed>): array{0: array<string, mixed>, 1: int}  $respond  Returns the response body and status.
 */
function fakePayRunXero(array &$log, callable $respond): void
{
    $handler = function (PendingRequest $request) use (&$log, $respond) {
        $method = $request->getMethod()->value;
        $path = str_replace('/payroll.xro/1.0/', '', $request->getUri()->getPath());
        $body = $request->body()?->all() ?? [];

        $log[] = $method.' '.$path.($body === [] ? '' : ' '.json_encode($body));

        [$payload, $status] = $respond($method, $path, $body);

        return MockResponse::make($payload, $status);
    };

    fakeSaloon([ListXeroRecordsRequest::class => $handler, SaveXeroRecordRequest::class => $handler]);
}

beforeEach(function () {
    if (! config()->has('data')) {
        config(['data' => require __DIR__.'/../../../vendor/spatie/laravel-data/config/data.php']);
    }
});

beforeEach(function () {
    Cache::flush();
    XeroToken::factory()->create(['current_tenant_id' => 'tenant-1']);
});

test('creating a pay run posts a draft for the calendar and takes Xero values', function () {
    $log = [];
    fakePayRunXero($log, fn (string $method): array => match ($method) {
        'GET' => [['PayRuns' => []], 200],
        default => [['PayRuns' => [[
            'PayRunID' => 'run-new', 'PayrollCalendarID' => '11111111-1111-4111-8111-111111111111',
            'PayRunStatus' => 'DRAFT', 'PayRunPeriodStartDate' => '2026-11-02T00:00:00', 'PaymentDate' => '2026-11-12T00:00:00',
        ]]], 200],
    });
    $payRun = XeroPayRunData::forCalendar(
        '11111111-1111-4111-8111-111111111111',
        periodStartDate: Carbon::parse('2026-11-02'),
        paymentDate: Carbon::parse('2026-11-12'),
    );

    $created = $payRun->createInXero();

    expect($created)->toBeTrue()
        ->and($payRun->PayRunID)->toBe('run-new')
        ->and($payRun->PayRunStatus)->toBe(XeroPayRunStatusEnum::DRAFT)
        ->and($payRun->PayRunPeriodStartDate->toDateString())->toBe('2026-11-02')
        ->and($payRun->PaymentDate->toDateString())->toBe('2026-11-12')
        ->and($log)->toBe([
            'GET PayRuns',
            'POST PayRuns '.json_encode([[
                'PayrollCalendarID' => '11111111-1111-4111-8111-111111111111',
                'PayRunPeriodStartDate' => '2026-11-02',
                'PaymentDate' => '2026-11-12',
            ]]),
        ]);
});

test('creating a pay run adopts an existing draft with matching dates instead of creating one', function () {
    $log = [];
    fakePayRunXero($log, fn (): array => [['pagination' => ['pageCount' => 1], 'PayRuns' => [[
        'PayRunID' => 'draft-1', 'PayrollCalendarID' => '11111111-1111-4111-8111-111111111111',
        'PayRunStatus' => 'DRAFT', 'PayRunPeriodStartDate' => '2026-11-02T00:00:00', 'PaymentDate' => '2026-11-12T00:00:00',
    ]]], 200]);
    $payRun = XeroPayRunData::forCalendar('11111111-1111-4111-8111-111111111111', periodStartDate: Carbon::parse('2026-11-02'));

    $created = $payRun->createInXero();

    expect($created)->toBeFalse()
        ->and($payRun->PayRunID)->toBe('draft-1')
        ->and($payRun->PayRunStatus)->toBe(XeroPayRunStatusEnum::DRAFT)
        ->and($payRun->PaymentDate->toDateString())->toBe('2026-11-12')
        ->and($log)->toBe(['GET PayRuns']);
});

test('creating a pay run throws when an existing draft has different dates', function () {
    $log = [];
    fakePayRunXero($log, fn (): array => [['pagination' => ['pageCount' => 1], 'PayRuns' => [[
        'PayRunID' => 'draft-1', 'PayrollCalendarID' => '11111111-1111-4111-8111-111111111111',
        'PayRunStatus' => 'DRAFT', 'PayRunPeriodStartDate' => '2026-11-09T00:00:00',
    ]]], 200]);
    $payRun = XeroPayRunData::forCalendar('11111111-1111-4111-8111-111111111111', periodStartDate: Carbon::parse('2026-11-02'));

    expect(fn () => $payRun->createInXero())->toThrow(XeroIntegrationException::class, 'draft-1')
        ->and($payRun->PayRunID)->toBe('')
        ->and($log)->toBe(['GET PayRuns']);
});

test('creating a pay run lists only the calendar\'s draft pay runs', function () {
    $mock = fakeSaloon([
        ListXeroRecordsRequest::class => MockResponse::make(['PayRuns' => []], 200),
        SaveXeroRecordRequest::class => MockResponse::make(['PayRuns' => [[
            'PayRunID' => 'run-new', 'PayrollCalendarID' => '11111111-1111-4111-8111-111111111111', 'PayRunStatus' => 'DRAFT',
        ]]], 200),
    ]);

    XeroPayRunData::forCalendar('11111111-1111-4111-8111-111111111111')->createInXero();

    $mock->assertSent(fn (mixed $request): bool => $request instanceof ListXeroRecordsRequest && $request->query()->get('where') === 'PayrollCalendarID=Guid("11111111-1111-4111-8111-111111111111") AND PayRunStatus=="DRAFT"');
});

test('creating a pay run throws when the pay run already exists in Xero', function () {
    $log = [];
    fakePayRunXero($log, fn (): array => [[], 200]);

    expect(fn () => (new XeroPayRunData('run-1', '11111111-1111-4111-8111-111111111111'))->createInXero())
        ->toThrow(LogicException::class, 'already exists')
        ->and($log)->toBeEmpty();
});

test('posting a draft pay run sets it to posted and takes Xero values', function () {
    $log = [];
    fakePayRunXero($log, fn (): array => [['PayRuns' => [[
        'PayRunID' => 'run-1', 'PayrollCalendarID' => '11111111-1111-4111-8111-111111111111', 'PayRunStatus' => 'POSTED',
    ]]], 200]);
    $payRun = new XeroPayRunData('run-1', '11111111-1111-4111-8111-111111111111', XeroPayRunStatusEnum::DRAFT);

    $payRun->postInXero();

    expect($payRun->PayRunStatus)->toBe(XeroPayRunStatusEnum::POSTED)
        ->and($log)->toBe(['POST PayRuns/run-1 '.json_encode([['PayRunID' => 'run-1', 'PayRunStatus' => 'POSTED']])]);
});

test('posting throws unless the pay run is a draft that exists in Xero', function (XeroPayRunData $payRun) {
    $log = [];
    fakePayRunXero($log, fn (): array => [[], 200]);

    expect(fn () => $payRun->postInXero())->toThrow(XeroValidationException::class, 'Only a draft pay run')
        ->and($log)->toBeEmpty();
})->with([
    'a posted pay run' => fn () => new XeroPayRunData('run-1', '11111111-1111-4111-8111-111111111111', XeroPayRunStatusEnum::POSTED),
    'a pay run not yet in Xero' => fn () => XeroPayRunData::forCalendar('11111111-1111-4111-8111-111111111111'),
]);

test('listing pay runs hydrates a known status as the enum and an unknown status as null', function () {
    $log = [];
    fakePayRunXero($log, fn (): array => [['pagination' => ['pageCount' => 1], 'PayRuns' => [
        ['PayRunID' => 'run-1', 'PayrollCalendarID' => '11111111-1111-4111-8111-111111111111', 'PayRunStatus' => 'POSTED'],
        ['PayRunID' => 'run-2', 'PayrollCalendarID' => '11111111-1111-4111-8111-111111111111', 'PayRunStatus' => 'SOME_NEW_STATUS'],
    ]], 200]);

    $payRuns = XeroPayRunData::list(['PayrollCalendarID' => '11111111-1111-4111-8111-111111111111']);

    expect($payRuns->pluck('PayRunStatus')->all())->toBe([XeroPayRunStatusEnum::POSTED, null])
        ->and($log)->toBe(['GET PayRuns']);
});
