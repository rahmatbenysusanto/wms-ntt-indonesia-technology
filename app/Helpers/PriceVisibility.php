<?php

/**
 * Check if prices should be hidden from UI/exports/API
 *
 * @return bool
 */
function shouldHidePrices(): bool
{
    return (bool) config('app.hide_prices', false);
}
