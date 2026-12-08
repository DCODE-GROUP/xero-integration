<?php

namespace Dcodegroup\XeroIntegration\Data\PayrollAU;

use Carbon\Carbon;
use Dcodegroup\XeroIntegration\Contracts\XeroGateway;
use Dcodegroup\XeroIntegration\Data\AbstractXeroData;
use Dcodegroup\XeroIntegration\Data\Contracts\HasXeroEndpoint;
use Dcodegroup\XeroIntegration\Data\Traits\ReadsFromXeroApi;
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
 * Xero replaces each line collection that is sent, so an update sends only the collections changed since the
 * payslip was loaded, and each sent collection must hold every line you want to keep. Lines are kept as
 * plain arrays in Xero's own shape. Xero rejects an edit to a posted pay run, and that surfaces as a
 * XeroValidationException.
 */
class XeroPayslipData extends AbstractXeroData implements HasXeroEndpoint
{
    use ReadsFromXeroApi;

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

    /**
     * The line collection values as Xero last returned them, keyed by collection name.
     *
     * @var array<string, array<int, array<string, mixed>>|null>
     */
    private array $loadedLineCollections = [];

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
     *
     * @throws XeroIntegrationException When Xero fails with anything other than not found.
     */
    public static function find(string $xeroId): ?self
    {
        try {
            $record = static::unwrap(app(XeroGateway::class)->action(static::getXeroEndpoint(), 'GET', [$xeroId]));
        } catch (XeroIntegrationException $exception) {
            if (str_contains($exception->getMessage(), 'with status 404')) {
                return null;
            }

            throw $exception;
        }

        return $record === null ? null : static::fromXeroArray($record)->rememberLoadedLineCollections();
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

        $this->adopt(static::fromXeroArray($record));
    }

    /**
     * The update body: the payslip ID and each line collection that is set and differs from the loaded value.
     * An explicit empty array that differs from the loaded value is sent, which clears that collection.
     *
     * @return array<string, mixed>
     */
    public function toXeroPayload(): array
    {
        $payload = ['PayslipID' => $this->PayslipID];

        foreach (static::LINE_COLLECTIONS as $collection) {
            $lines = $this->{$collection};

            if ($lines === null || $lines === ($this->loadedLineCollections[$collection] ?? null)) {
                continue;
            }

            $payload[$collection] = array_values($lines);
        }

        return $payload;
    }

    /**
     * Record the current line collections as the loaded values, so only later changes are sent.
     */
    protected function rememberLoadedLineCollections(): static
    {
        foreach (static::LINE_COLLECTIONS as $collection) {
            $this->loadedLineCollections[$collection] = $this->{$collection};
        }

        return $this;
    }

    public function toXeroArray(): array
    {
        return $this->toXeroPayload();
    }

    /**
     * @throws LogicException Payslips are read through the direct API. Use fromXeroArray().
     */
    public static function fromXero(XeroModel $xeroObject): self
    {
        throw new LogicException('Payslips are read through the direct API. Use fromXeroArray().');
    }

    /**
     * Take Xero's values from a saved payslip.
     */
    protected function adopt(self $saved): void
    {
        foreach (get_object_vars($saved) as $property => $value) {
            $this->{$property} = $value;
        }

        $this->rememberLoadedLineCollections();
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
