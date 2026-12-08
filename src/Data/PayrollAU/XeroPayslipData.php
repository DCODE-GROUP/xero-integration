<?php

namespace Dcodegroup\XeroIntegration\Data\PayrollAU;

use Carbon\Carbon;
use Dcodegroup\XeroIntegration\Contracts\XeroGateway;
use Dcodegroup\XeroIntegration\Data\AbstractXeroData;
use Dcodegroup\XeroIntegration\Data\Contracts\HasXeroEndpoint;
use Dcodegroup\XeroIntegration\Enums\XeroApiEnum;
use Dcodegroup\XeroIntegration\Enums\XeroRelationshipsEnum;
use Dcodegroup\XeroIntegration\Exceptions\XeroIntegrationException;
use Dcodegroup\XeroIntegration\Http\Saloon\Endpoints\XeroEndpoint;
use LogicException;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Casts\DateTimeInterfaceCast;
use XeroPHP\Remote\Model as XeroModel;

/**
 * A Xero AU payslip. Only the line collections can be changed, and only while the pay run is a draft.
 *
 * Xero replaces each line collection that is sent, so send every line you want to keep. Lines are kept as
 * plain arrays in Xero's own shape. Xero rejects an edit to a posted pay run, and that surfaces as a
 * XeroValidationException.
 */
class XeroPayslipData extends AbstractXeroData implements HasXeroEndpoint
{
    /**
     * The line collections Xero lets you change on a payslip.
     *
     * @var list<string>
     */
    public const LINE_COLLECTIONS = [
        'EarningsLines',
        'LeaveEarningsLines',
        'TimesheetEarningsLines',
        'DeductionLines',
        'SuperannuationLines',
        'ReimbursementLines',
    ];

    public function __construct(
        public string $PayslipID,
        public ?string $EmployeeID = null,
        public ?float $Wages = null,
        public ?float $Deductions = null,
        public ?float $Tax = null,
        public ?float $Super = null,
        public ?float $Reimbursements = null,
        public ?float $NetPay = null,
        /** @var array<int, array<string, mixed>>|null */
        public ?array $EarningsLines = null,
        /** @var array<int, array<string, mixed>>|null */
        public ?array $LeaveEarningsLines = null,
        /** @var array<int, array<string, mixed>>|null */
        public ?array $TimesheetEarningsLines = null,
        /** @var array<int, array<string, mixed>>|null */
        public ?array $DeductionLines = null,
        /** @var array<int, array<string, mixed>>|null */
        public ?array $SuperannuationLines = null,
        /** @var array<int, array<string, mixed>>|null */
        public ?array $ReimbursementLines = null,
        #[WithCast(DateTimeInterfaceCast::class, format: ['Y-m-d\TH:i:s', 'Y-m-d'], timeZone: 'UTC', setTimeZone: 'UTC')]
        public ?Carbon $UpdatedDateUTC = null,
    ) {}

    protected string $key = 'PayslipID';

    public static function getXeroRelationship(): XeroRelationshipsEnum
    {
        return XeroRelationshipsEnum::PAYSLIP_AU;
    }

    public static function getXeroEndpoint(): XeroEndpoint
    {
        return new XeroEndpoint(
            api: XeroApiEnum::PAYROLL_AU,
            resource: 'Payslip',
            idKey: 'PayslipID',
        );
    }

    /**
     * Xero returns a single payslip as an object, not a one-item list, so it is read through an action call.
     */
    public static function find(string $xeroId): ?self
    {
        $record = static::unwrap(app(XeroGateway::class)->action(static::getXeroEndpoint(), 'GET', [$xeroId]));

        return $record === null ? null : static::fromXeroArray($record);
    }

    /**
     * Send the line collections that are set (not null) to Xero and take Xero's version of the payslip.
     *
     * @throws XeroIntegrationException When Xero does not return the payslip.
     */
    public function updateInXero(): void
    {
        $record = static::unwrap(app(XeroGateway::class)->action(
            static::getXeroEndpoint(),
            'POST',
            [$this->PayslipID],
            XeroApiEnum::PAYROLL_AU->wrapRecord('Payslip', $this->toXeroPayload()),
        ));

        if ($record === null) {
            throw new XeroIntegrationException('Xero did not return the updated payslip.');
        }

        $saved = static::fromXeroArray($record);

        foreach (get_object_vars($saved) as $property => $value) {
            $this->{$property} = $value;
        }
    }

    /**
     * The update body: the payslip ID and each line collection that is set.
     *
     * @return array<string, mixed>
     */
    public function toXeroPayload(): array
    {
        $payload = ['PayslipID' => $this->PayslipID];

        foreach (static::LINE_COLLECTIONS as $collection) {
            if ($this->{$collection} !== null) {
                $payload[$collection] = array_values($this->{$collection});
            }
        }

        return $payload;
    }

    public function toXeroArray(): array
    {
        return $this->toXeroPayload();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromXeroArray(array $payload): self
    {
        return static::factory()->withoutMagicalCreation()->from($payload);
    }

    /**
     * @throws LogicException Payslips are read through the direct API. Use fromXeroArray().
     */
    public static function fromXero(XeroModel $xeroObject): self
    {
        throw new LogicException('Payslips are read through the direct API. Use fromXeroArray().');
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>|null
     */
    protected static function unwrap(array $response): ?array
    {
        $record = $response['Payslip'] ?? ($response['Payslips'][0] ?? null);

        return is_array($record) ? $record : null;
    }
}
