<?php

declare(strict_types=1);

if (!function_exists('bootstrap_abort')) {
    function bootstrap_abort(): never
    {
        throw new RuntimeException('abort');
    }
}
