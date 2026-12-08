<?php

namespace Dcodegroup\XeroIntegration\Services\Casts;

use BackedEnum;
use Spatie\LaravelData\Casts\Cast;
use Spatie\LaravelData\Support\Creation\CreationContext;
use Spatie\LaravelData\Support\DataProperty;

/**
 * Casts a value to a backed enum case, or null when the value is empty or not a case of the enum.
 * Unlike EnumCast, a value added by Xero later does not fail the whole record.
 */
class TolerantEnumCast implements Cast
{
    /**
     * @param  class-string<BackedEnum>  $enumClass
     */
    public function __construct(protected string $enumClass) {}

    public function cast(DataProperty $property, mixed $value, array $properties, CreationContext $context): ?BackedEnum
    {
        if ($value instanceof $this->enumClass) {
            return $value;
        }

        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        return $this->enumClass::tryFrom($value);
    }
}
