<?php

namespace Dcodegroup\XeroIntegration\Enums;

use XeroPHP\Models\Accounting\Account;
use XeroPHP\Models\Accounting\Address;
use XeroPHP\Models\Accounting\Contact;
use XeroPHP\Models\Accounting\Contact\ContactPerson;
use XeroPHP\Models\Accounting\CreditNote;
use XeroPHP\Models\Accounting\Invoice;
use XeroPHP\Models\Accounting\Item;
use XeroPHP\Models\Accounting\Item\Purchase as ItemPurchase;
use XeroPHP\Models\Accounting\LineItem;
use XeroPHP\Models\Accounting\Overpayment;
use XeroPHP\Models\Accounting\Payment;
use XeroPHP\Models\Accounting\Phone;
use XeroPHP\Models\Accounting\Prepayment;
use XeroPHP\Models\Accounting\PurchaseOrder;
use XeroPHP\Models\Accounting\Quote;
use XeroPHP\Models\Accounting\TaxRate;
use XeroPHP\Models\Accounting\TrackingCategory;
use XeroPHP\Models\PayrollAU\Employee as EmployeeAU;
use XeroPHP\Models\PayrollAU\LeaveApplication as LeaveApplicationAU;
use XeroPHP\Models\PayrollAU\PayItem as PayItemAU;
use XeroPHP\Models\PayrollAU\PayrollCalendar as PayrollCalendarAU;
use XeroPHP\Models\PayrollAU\PayRun as PayRunAU;
use XeroPHP\Models\PayrollAU\Payslip as PayslipAU;
use XeroPHP\Models\PayrollAU\Timesheet as TimesheetAU;
use XeroPHP\Models\PayrollAU\Timesheet\TimesheetLine as TimesheetLineAU;

enum XeroRelationshipsEnum: string
{
    case ACCOUNT = 'account';
    case ADDRESS = 'address';
    case CONTACT = 'contact';
    case CONTACT_PERSON = 'contactPerson';
    case CREDIT_NOTE = 'creditNote';
    case INVOICE = 'invoice';
    case ITEM = 'item';
    case ITEM_PURCHASE_OR_SALE = 'itemPurchaseOrSale';
    case LINE_ITEM = 'lineItem';
    case OVERPAYMENT = 'overpayment';
    case PAYMENT = 'payment';
    case PHONE = 'phone';
    case PREPAYMENT = 'prepayment';
    case PURCHASE_ORDER = 'purchaseOrder';
    case QUOTE = 'quote';
    case TIMESHEET_AU = 'timesheet_au';
    case TIMESHEET_LINE_AU = 'timesheet_line_au';
    case TAX_RATE = 'taxRate';
    case LEAVE_APPLICATION_AU = 'leave_application_au';
    case ITEM_TRACKING_CATEGORY = 'trackingCategory';
    case EMPLOYEE_AU = 'employee_au';
    // Earnings rates have no endpoint of their own: Xero returns them inside the PayItems resource.
    case EARNINGS_RATE_AU = 'earnings_rate_au';
    case PAYROLL_CALENDAR_AU = 'payroll_calendar_au';
    case PAY_RUN_AU = 'pay_run_au';
    case PAYSLIP_AU = 'payslip_au';

    public function getModelClass(): string
    {
        return match ($this) {
            self::ACCOUNT => Account::class,
            self::ADDRESS => Address::class,
            self::CONTACT => Contact::class,
            self::CONTACT_PERSON => ContactPerson::class,
            self::CREDIT_NOTE => CreditNote::class,
            self::INVOICE => Invoice::class,
            self::ITEM => Item::class,
            self::ITEM_PURCHASE_OR_SALE => ItemPurchase::class,
            self::LINE_ITEM => LineItem::class,
            self::OVERPAYMENT => Overpayment::class,
            self::PAYMENT => Payment::class,
            self::PHONE => Phone::class,
            self::PREPAYMENT => Prepayment::class,
            self::PURCHASE_ORDER => PurchaseOrder::class,
            self::QUOTE => Quote::class,
            self::TIMESHEET_AU => TimesheetAU::class,
            self::TIMESHEET_LINE_AU => TimesheetLineAU::class,
            self::LEAVE_APPLICATION_AU => LeaveApplicationAU::class,
            self::TAX_RATE => TaxRate::class,
            self::ITEM_TRACKING_CATEGORY => TrackingCategory::class,
            self::EMPLOYEE_AU => EmployeeAU::class,
            self::EARNINGS_RATE_AU => PayItemAU::class,
            self::PAYROLL_CALENDAR_AU => PayrollCalendarAU::class,
            self::PAY_RUN_AU => PayRunAU::class,
            self::PAYSLIP_AU => PayslipAU::class,
        };
    }

    public static function values(): array
    {
        return array_map(fn ($case) => $case->value, self::cases());
    }
}
