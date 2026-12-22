<?php

declare(strict_types=1);

namespace Modules\Financial\Calc;

final class TotalsOutOfRange extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The amounts are too large to calculate.');
    }
}
