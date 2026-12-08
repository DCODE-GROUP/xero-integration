<?php

namespace Dcodegroup\XeroIntegration\Enums;

/**
 * Payroll AU 1.0 pay runs are Draft until posted. Posted pay runs can no longer be changed.
 */
enum XeroPayRunStatusEnum: string
{
    case DRAFT = 'DRAFT';
    case POSTED = 'POSTED';

    public function getLabel(): string
    {
        return match ($this) {
            self::DRAFT => 'Draft',
            self::POSTED => 'Posted',
        };
    }
}
