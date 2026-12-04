<?php

declare(strict_types=1);

namespace Cms\Rentals;

/**
 * A BASKET LINE THAT COULD NOT BE HELD at the checkout (`Rental::holdFor()`):
 * which line, by its place in the basket, and why, in words for the renter.
 */
final class Unavailable extends \RuntimeException
{
    public function __construct(public readonly int $basketLine, string $message)
    {
        parent::__construct($message);
    }
}
