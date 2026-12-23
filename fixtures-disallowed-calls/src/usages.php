<?php

declare(strict_types=1);

namespace DisallowedCalls;

use DisallowedCalls\Legacy\Old;
use DisallowedCalls\Legacy\OldContract;
use DisallowedCalls\Legacy\OldTrait;

function instantiations(string $class): void
{
    new Service();
    new Child();
    new \ArrayObject();
    new Old();
    $name = Service::class;
    new $name();
    new $class();
    new class() extends Service {
        public function again(): self
        {
            return new self();
        }
    };
    new Unknown();
}

function calls(Service $service, Contract $contract, ?Service $maybe, \DateTime $date): void
{
    helper();
    $service->run();
    $contract->run();
    $maybe?->run();
    $date->modify('+1 day');
    Service::create();
    Child::create();
    Service::other();
    $service->allowed();
}

function firstClassCallables(Service $service, Contract $contract, \DateTime $date): void
{
    helper(...);
    md5(...);
    strlen(...);
    $service->run(...);
    $contract->run(...);
    $date->modify(...);
    $service->allowed(...);
    Service::create(...);
    Service::other(...);
    Old::anything(...);
}

function dynamicNames(Service $service, string $unknown): void
{
    $method = 'run';
    $service->$method();
    $service->$method(...);
    $service->$unknown();
    $static = 'create';
    Service::$static();
    $function = 'md5';
    $function('x');
    $property = 'state';
    $service->$property;
}

function callableParameters(array $values): void
{
    array_map('md5', $values);
    array_map([Service::class, 'create'], $values);
    array_map(helper(...), $values);
}

function shippedSets(string $a, string $b, array $values): void
{
    eval($a);
    var_dump($a);
    print_r($a);
    print_r($a, true);
    phpinfo();
    exec($a);
    `ls`;
    shell_exec($a);
    md5($a);
    sha1($a);
    hash('md5', $a);
    hash('sha256', $a);
    mt_rand();
    in_array($a, $values);
    in_array($a, $values, true);
    htmlspecialchars($a);
    htmlspecialchars($a, \ENT_QUOTES);
}

class UsesLegacy extends Old implements OldContract
{
    use OldTrait;

    private Forbidden $forbidden;

    public ?Old $old = null;

    public function type(Forbidden|Old $value, OldContract&Contract $both): Forbidden
    {
        if ($value instanceof Old) {
            return $this->forbidden;
        }

        return $value;
    }
}

#[Marker]
function rest(Service $service): mixed
{
    global $anything;
    $service->state = 'x';
    Service::$shared = 1;
    echo \PHP_OS, Service::OLD, Suit::Spades->name, Suit::Hearts->name, $_GET['x'];
    if ($anything) {
        goto end;
    } elseif ($service->state) {
        echo 1;
    } else {
        echo 2;
    }
    switch ($anything) {
        default:
            break;
    }
    require 'nothing.php';
    end:

    return null;
}
