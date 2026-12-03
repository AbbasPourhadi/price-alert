<?php

namespace App\Contracts;

interface GoldPriceProvider
{
    public function current(): int;
}
