<?php

declare(strict_types=1);

namespace App;

function greet(string $name): string
{
    sprintf('Hello %s', $name); // reported

    $message = sprintf('Hello %s', $name); // not reported: assigned
    echo sprintf('Bye %s', $name); // not reported: echoed

    return \sprintf('%s!', $message); // not reported: returned
}
