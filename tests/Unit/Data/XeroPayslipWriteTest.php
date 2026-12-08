<?php

use Dcodegroup\XeroIntegration\Data\PayrollAU\XeroPayslipData;
use Dcodegroup\XeroIntegration\Exceptions\XeroIntegrationException;
use Dcodegroup\XeroIntegration\Http\Saloon\Requests\XeroActionBodyRequest;
use Dcodegroup\XeroIntegration\Http\Saloon\Requests\XeroActionRequest;
use Dcodegroup\XeroIntegration\Models\XeroToken;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

/**
 * Fake Xero's payslip endpoints, logging each request as "METHOD path body".
 *
 * @param  array<int, string>  $log
 * @param  array<string, mixed>  $response
 */
function fakePayslipXero(array &$log, array $response = [], int $status = 200): void
{
    $handler = function (PendingRequest $request) use (&$log, $response, $status) {
        $path = str_replace('/payroll.xro/1.0/', '', $request->getUri()->getPath());
        $body = $request->body()?->all() ?? [];

        $log[] = $request->getMethod()->value.' '.$path.($body === [] ? '' : ' '.json_encode($body));

        return MockResponse::make($response, $status);
    };

    fakeSaloon([XeroActionRequest::class => $handler, XeroActionBodyRequest::class => $handler]);
}

beforeEach(function () {
    if (! config()->has('data')) {
        config(['data' => require __DIR__.'/../../../vendor/spatie/laravel-data/config/data.php']);
    }
});

beforeEach(function () {
    XeroToken::factory()->create(['current_tenant_id' => 'tenant-1']);
});

test('find reads a single payslip object and maps its fields', function () {
    $log = [];
    fakePayslipXero($log, ['Payslip' => [
        'PayslipID' => 'payslip-1', 'EmployeeID' => '22222222-2222-4222-8222-222222222222',
        'Wages' => '1000.50', 'NetPay' => '810.50',
        'EarningsLines' => [['EarningsRateID' => 'rate-1', 'NumberOfUnits' => 38]],
    ]]);

    $payslip = XeroPayslipData::find('payslip-1');

    expect($payslip)->toBeInstanceOf(XeroPayslipData::class)
        ->and($payslip->PayslipID)->toBe('payslip-1')
        ->and($payslip->EmployeeID)->toBe('22222222-2222-4222-8222-222222222222')
        ->and($payslip->Wages)->toBe(1000.5)
        ->and($payslip->NetPay)->toBe(810.5)
        ->and($payslip->EarningsLines)->toBe([['EarningsRateID' => 'rate-1', 'NumberOfUnits' => 38]])
        ->and($payslip->DeductionLines)->toBeNull()
        ->and($log)->toBe(['GET Payslip/payslip-1']);
});

test('find also accepts a one-item payslip list', function () {
    $log = [];
    fakePayslipXero($log, ['Payslips' => [['PayslipID' => 'payslip-2']]]);

    expect(XeroPayslipData::find('payslip-2')->PayslipID)->toBe('payslip-2')
        ->and($log)->toBe(['GET Payslip/payslip-2']);
});

test('find returns null when Xero sends no payslip', function () {
    $log = [];
    fakePayslipXero($log, []);

    expect(XeroPayslipData::find('payslip-1'))->toBeNull()
        ->and($log)->toBe(['GET Payslip/payslip-1']);
});

test('find returns null when Xero answers not found', function () {
    $log = [];
    fakePayslipXero($log, ['Message' => 'not found'], 404);

    expect(XeroPayslipData::find('missing'))->toBeNull()
        ->and($log)->toBe(['GET Payslip/missing']);
});

test('find still throws the package exception for other Xero errors', function () {
    $log = [];
    fakePayslipXero($log, ['Message' => 'server error'], 500);

    expect(fn () => XeroPayslipData::find('payslip-1'))->toThrow(XeroIntegrationException::class, 'status 500')
        ->and($log)->toBe(['GET Payslip/payslip-1']);
});

test('updating a payslip sends its id only when no line collection is set', function () {
    $log = [];
    fakePayslipXero($log, ['Payslip' => ['PayslipID' => 'payslip-1']]);
    $payslip = new XeroPayslipData(PayslipID: 'payslip-1');

    $payslip->updateInXero();

    expect($log)->toBe(['POST Payslip/payslip-1 '.json_encode([['PayslipID' => 'payslip-1']])]);
});

test('updating a payslip sends only the line collection that is set, as a list', function (string $collection) {
    $log = [];
    $line = ['Amount' => 125.5, 'Description' => 'Bonus'];
    fakePayslipXero($log, ['Payslip' => ['PayslipID' => 'payslip-1', $collection => [$line]]]);
    $payslip = new XeroPayslipData(PayslipID: 'payslip-1');
    $payslip->{$collection} = [5 => $line];

    $payslip->updateInXero();

    expect($log)->toBe(['POST Payslip/payslip-1 '.json_encode([['PayslipID' => 'payslip-1', $collection => [$line]]])])
        ->and($payslip->{$collection})->toBe([$line]);
})->with(XeroPayslipData::LINE_COLLECTIONS);

test('updating a payslip takes the saved line collections from Xero', function () {
    $log = [];
    $saved = ['EarningsRateID' => 'rate-1', 'NumberOfUnits' => 40];
    fakePayslipXero($log, ['Payslip' => ['PayslipID' => 'payslip-1', 'EarningsLines' => [$saved], 'Wages' => '1200']]);
    $payslip = new XeroPayslipData(PayslipID: 'payslip-1', EarningsLines: [['EarningsRateID' => 'rate-1', 'NumberOfUnits' => 38]]);

    $payslip->updateInXero();

    expect($payslip->EarningsLines)->toBe([$saved])
        ->and($payslip->Wages)->toBe(1200.0);
});

test('updating a payslip throws when Xero does not return it', function () {
    $log = [];
    fakePayslipXero($log, []);
    $payslip = new XeroPayslipData(PayslipID: 'payslip-1', DeductionLines: []);

    expect(fn () => $payslip->updateInXero())->toThrow(XeroIntegrationException::class, 'did not return the updated payslip')
        ->and($log)->toHaveCount(1);
});

test('updating a found payslip sends no line collection that is unchanged since it was loaded', function () {
    $log = [];
    fakePayslipXero($log, ['Payslip' => [
        'PayslipID' => 'payslip-1',
        'EarningsLines' => [['EarningsRateID' => 'rate-1', 'NumberOfUnits' => 38]],
        'DeductionLines' => [['DeductionTypeID' => 'deduction-1', 'Amount' => 20]],
    ]]);
    $payslip = XeroPayslipData::find('payslip-1');

    $payslip->updateInXero();

    expect($log)->toBe(['GET Payslip/payslip-1', 'POST Payslip/payslip-1 '.json_encode([['PayslipID' => 'payslip-1']])]);
});

test('an earnings-only edit to a found payslip omits the loaded deduction lines', function () {
    $log = [];
    $earning = ['EarningsRateID' => 'rate-1', 'NumberOfUnits' => 40];
    fakePayslipXero($log, ['Payslip' => [
        'PayslipID' => 'payslip-1',
        'EarningsLines' => [['EarningsRateID' => 'rate-1', 'NumberOfUnits' => 38]],
        'DeductionLines' => [['DeductionTypeID' => 'deduction-1', 'Amount' => 20]],
    ]]);
    $payslip = XeroPayslipData::find('payslip-1');
    $payslip->EarningsLines = [$earning];

    $payslip->updateInXero();

    expect($log)->toBe(['GET Payslip/payslip-1', 'POST Payslip/payslip-1 '.json_encode([['PayslipID' => 'payslip-1', 'EarningsLines' => [$earning]]])]);
});

test('an explicit empty collection on a found payslip is sent as an empty list to clear it', function () {
    $log = [];
    fakePayslipXero($log, ['Payslip' => [
        'PayslipID' => 'payslip-1',
        'DeductionLines' => [['DeductionTypeID' => 'deduction-1', 'Amount' => 20]],
    ]]);
    $payslip = XeroPayslipData::find('payslip-1');
    $payslip->DeductionLines = [];

    $payslip->updateInXero();

    expect($log)->toBe(['GET Payslip/payslip-1', 'POST Payslip/payslip-1 '.json_encode([['PayslipID' => 'payslip-1', 'DeductionLines' => []]])]);
});

test('a found payslip that is saved again sends only the changes made since the last save', function () {
    $log = [];
    $earning = ['EarningsRateID' => 'rate-1', 'NumberOfUnits' => 40];
    fakePayslipXero($log, ['Payslip' => ['PayslipID' => 'payslip-1', 'EarningsLines' => [$earning]]]);
    $payslip = XeroPayslipData::find('payslip-1');
    $payslip->EarningsLines = [$earning];
    $payslip->updateInXero();

    $payslip->updateInXero();

    expect($log)->toHaveCount(3)
        ->and($log[2])->toBe('POST Payslip/payslip-1 '.json_encode([['PayslipID' => 'payslip-1']]));
});
