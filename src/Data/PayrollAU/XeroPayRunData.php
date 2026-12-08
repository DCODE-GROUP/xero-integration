<?php

namespace Dcodegroup\XeroIntegration\Data\PayrollAU;

use Carbon\Carbon;
use Dcodegroup\XeroIntegration\Contracts\XeroGateway;
use Dcodegroup\XeroIntegration\Data\AbstractXeroData;
use Dcodegroup\XeroIntegration\Data\Contracts\HasXeroEndpoint;
use Dcodegroup\XeroIntegration\Data\Contracts\ListsXeroRecords;
use Dcodegroup\XeroIntegration\Data\Traits\ReadsFromXeroApi;
use Dcodegroup\XeroIntegration\Enums\XeroApiEnum;
use Dcodegroup\XeroIntegration\Enums\XeroPayRunStatusEnum;
use Dcodegroup\XeroIntegration\Enums\XeroRelationshipsEnum;
use Dcodegroup\XeroIntegration\Exceptions\XeroIntegrationException;
use Dcodegroup\XeroIntegration\Exceptions\XeroValidationException;
use Dcodegroup\XeroIntegration\Http\Saloon\Endpoints\XeroEndpoint;
use Dcodegroup\XeroIntegration\Services\Casts\TolerantEnumCast;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use LogicException;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Casts\DateTimeInterfaceCast;
use XeroPHP\Remote\Model as XeroModel;

/**
 * A Xero AU pay run. Read it, create a draft for a payroll calendar with `forCalendar()` and `createInXero()`,
 * and finalise it with `postInXero()`. Payslips are edited through XeroPayslipData.
 */
class XeroPayRunData extends AbstractXeroData implements HasXeroEndpoint, ListsXeroRecords
{
    use ReadsFromXeroApi;

    public function __construct(
        public string $PayRunID,
        public string $PayrollCalendarID,
        #[WithCast(TolerantEnumCast::class, XeroPayRunStatusEnum::class)]
        public ?XeroPayRunStatusEnum $PayRunStatus = null,
        #[WithCast(DateTimeInterfaceCast::class, format: ['Y-m-d\TH:i:s', 'Y-m-d'], timeZone: 'UTC')]
        public ?Carbon $PayRunPeriodStartDate = null,
        #[WithCast(DateTimeInterfaceCast::class, format: ['Y-m-d\TH:i:s', 'Y-m-d'], timeZone: 'UTC')]
        public ?Carbon $PayRunPeriodEndDate = null,
        #[WithCast(DateTimeInterfaceCast::class, format: ['Y-m-d\TH:i:s', 'Y-m-d'], timeZone: 'UTC')]
        public ?Carbon $PaymentDate = null,
        public ?string $PayslipMessage = null,
        /** @var array<int, array<string, mixed>>|null */
        public ?array $Payslips = null,
        public ?float $Wages = null,
        public ?float $Deductions = null,
        public ?float $Tax = null,
        public ?float $Super = null,
        public ?float $Reimbursement = null,
        public ?float $NetPay = null,
        #[WithCast(DateTimeInterfaceCast::class, format: ['Y-m-d\TH:i:s', 'Y-m-d'], timeZone: 'UTC', setTimeZone: 'UTC')]
        public ?Carbon $UpdatedDateUTC = null,
    ) {}

    public static function getXeroRelationship(): XeroRelationshipsEnum
    {
        return XeroRelationshipsEnum::PAY_RUN_AU;
    }

    public static function getXeroEndpoint(): XeroEndpoint
    {
        return new XeroEndpoint(
            api: XeroApiEnum::PAYROLL_AU,
            resource: 'PayRuns',
            idKey: 'PayRunID',
            guidFilters: ['PayrollCalendarID', 'PayRunID'],
            paginated: true,
        );
    }

    /**
     * @throws LogicException Pay runs are read through the direct API. Use fromXeroArray().
     */
    public static function fromXero(XeroModel $xeroObject): self
    {
        throw new LogicException('Pay runs are read through the direct API. Use fromXeroArray().');
    }

    /**
     * A pay run that does not exist in Xero yet. Dates left out are derived by Xero from the payroll calendar.
     */
    public static function forCalendar(
        string $payrollCalendarID,
        ?Carbon $periodStartDate = null,
        ?Carbon $periodEndDate = null,
        ?Carbon $paymentDate = null,
    ): self {
        return new self(
            PayRunID: '',
            PayrollCalendarID: $payrollCalendarID,
            PayRunPeriodStartDate: $periodStartDate,
            PayRunPeriodEndDate: $periodEndDate,
            PaymentDate: $paymentDate,
        );
    }

    /**
     * Create the pay run in Xero as a draft, and take Xero's values for it.
     *
     * Only one draft is allowed per payroll calendar here. An existing draft whose dates match the ones set on
     * this pay run is adopted instead of creating another. Dates that are not set are not compared.
     *
     * @return bool True when a new draft was created, false when an existing draft was adopted.
     *
     * @throws LogicException When the pay run already exists in Xero.
     * @throws XeroIntegrationException When a draft with different dates already exists for the calendar.
     * @throws XeroValidationException When Xero rejects the pay run.
     * @throws LockTimeoutException When another create for the same calendar holds the lock for over 30 seconds.
     */
    public function createInXero(): bool
    {
        if ($this->PayRunID !== '') {
            throw new LogicException("The pay run {$this->PayRunID} already exists in Xero.");
        }

        return Cache::lock($this->lockKey(), 300)->block(30, function (): bool {
            $draft = $this->findExistingDraft();

            if ($draft !== null) {
                if (! $this->hasSameDatesAs($draft)) {
                    throw new XeroIntegrationException("A draft pay run ({$draft->PayRunID}) already exists for this payroll calendar with different dates.");
                }

                $this->adopt($draft);

                return false;
            }

            $this->adopt(static::fromXeroArray($this->gateway()->save(static::getXeroEndpoint(), $this->toXeroPayload())));

            return true;
        });
    }

    /**
     * Post the draft pay run, which finalises its payslips. Xero does not allow this to be undone.
     *
     * @throws XeroValidationException When the pay run is not a draft.
     */
    public function postInXero(): void
    {
        if ($this->PayRunID === '' || $this->PayRunStatus !== XeroPayRunStatusEnum::DRAFT) {
            throw new XeroValidationException('Only a draft pay run that exists in Xero can be posted.');
        }

        $this->adopt(static::fromXeroArray($this->gateway()->save(
            static::getXeroEndpoint(),
            ['PayRunID' => $this->PayRunID, 'PayRunStatus' => XeroPayRunStatusEnum::POSTED->value],
            $this->PayRunID,
        )));
    }

    /**
     * The create body: the calendar and any dates that are set.
     *
     * @return array<string, mixed>
     */
    public function toXeroPayload(): array
    {
        return array_filter([
            'PayrollCalendarID' => $this->PayrollCalendarID,
            'PayRunPeriodStartDate' => $this->PayRunPeriodStartDate?->toDateString(),
            'PayRunPeriodEndDate' => $this->PayRunPeriodEndDate?->toDateString(),
            'PaymentDate' => $this->PaymentDate?->toDateString(),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public function toXeroArray(): array
    {
        return $this->toXeroPayload();
    }

    protected function lockKey(): string
    {
        return strtolower("xero-integration:pay-run:{$this->PayrollCalendarID}");
    }

    protected function findExistingDraft(): ?self
    {
        return static::list([
            'PayrollCalendarID' => $this->PayrollCalendarID,
            'PayRunStatus' => XeroPayRunStatusEnum::DRAFT->value,
        ])->first(fn (self $payRun): bool => $payRun->PayRunStatus === XeroPayRunStatusEnum::DRAFT);
    }

    protected function hasSameDatesAs(self $other): bool
    {
        foreach (['PayRunPeriodStartDate', 'PayRunPeriodEndDate', 'PaymentDate'] as $date) {
            if ($this->{$date} !== null && $this->{$date}->toDateString() !== $other->{$date}?->toDateString()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Take Xero's values from a saved pay run.
     */
    protected function adopt(self $saved): void
    {
        foreach (get_object_vars($saved) as $property => $value) {
            $this->{$property} = $value;
        }
    }

    protected function gateway(): XeroGateway
    {
        return app(XeroGateway::class);
    }

    public function payrollCalendar(): ?XeroPayrollCalendarData
    {
        return XeroPayrollCalendarData::findCached($this->PayrollCalendarID);
    }
}
